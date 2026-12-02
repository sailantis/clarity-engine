<?php

namespace Clarity\Engine\Compiler;

use Clarity\ClarityException;

/**
 * Extracted from Clarity\Engine\Compiler to keep each file small. See that class for docs.
 */
trait ControlFlowTrait
{

    /**
     * `{% for %} … ` header: `name in expr`, `key, value in expr`, or
     * `var in start..end [step n]`.
     *
     * The bound names use the variable-name characters, high bytes included, so a
     * non-ASCII loop variable matches here. The first name also matches `.`.
     * registerVar() and Tokenizer::isIdentifier() check the names afterwards.
     */
    private const RE_FOR_IN = '/^([a-zA-Z_\x80-\xff][a-zA-Z0-9_.\x80-\xff]*)(?:\s*,\s*([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*))?\s+in\s+(.+?)(?:(\.\.\.?)(.+?)(?:\s+step\s+(.+?))?)?(?:\s+if\s+(.+))?$/s';

    /**
     * Compile {% for item in list %} → PHP foreach.
     * Compile {% for key, item in list %} → PHP foreach.
     * Compile {% for i in start..end %} / {% for i in start...end [step N] %} → native PHP for.
     *
     * Two-variable form: the FIRST name is the KEY and the SECOND is the VALUE.
     *
     * Range syntax:
     *   ..   inclusive upper bound  (start ≤ i ≤ end)
     *   ...  exclusive upper bound  (start ≤ i < end)
     * An optional `step N` suffix controls the increment (default: 1).
     */
    private function compileFor(string $rest, string $sourcePath, int $tplLine): string
    {
        $this->assertNestingAllowed($sourcePath, $tplLine);

        $rest = trim($rest);

        if (!\preg_match(self::RE_FOR_IN, $rest, $m)) {
            throw new ClarityException("Malformed for directive: 'for {$rest}'", $sourcePath, $tplLine);
        }

        // Range syntax: varName in startExpr(..|...)endExpr [step stepExpr]
        if (isset($m[4]) && $m[4] !== '') {
            // Evaluate bounds in the current (outer) scope before registering the loop var
            $start     = $this->withLocation(fn() => $this->tokenizer->processCondition(trim($m[3])), $sourcePath, $tplLine);
            $inclusive = ($m[4] === '..');
            $end       = $this->withLocation(fn() => $this->tokenizer->processCondition(trim($m[5])), $sourcePath, $tplLine);
            $step      = isset($m[6]) && $m[6] !== ''
                ? $this->withLocation(fn() => $this->tokenizer->processCondition(trim($m[6])), $sourcePath, $tplLine)
                : '1';
            $cmp       = $inclusive ? '<=' : '<';

            // Allocate a local PHP variable for the iteration variable (same name as template var)
            $itemTplName = trim($m[1]);
            $itemPhpVar  = '$' . $itemTplName;
            $restore     = [];
            $this->bindDynamicVar($itemTplName, $restore, $tplLine);

            $this->forStack[] = [
                'type'       => 'for',
                'restore'    => $restore,
                'ifDepth'    => $this->ifDepth,
                'headerLine' => -1,
                'hasElse'    => false,
                'filtered'   => false,
                'level'      => -1,
            ];
            $this->forHeaderPending = true;
            $this->forStack[\array_key_last($this->forStack)]['level'] = $this->pushBreakLevel('for');

            $rangeLines = [];

            if ($this->debugMode) {
                $srcLabel = addslashes($sourcePath . ':' . $tplLine);
                $rangeLines[] = "if ({$step} === 0) { throw new \\RuntimeException('Clarity: range step cannot be zero ({$srcLabel})'); }";
                $rangeLines[] = "if (({$end} - {$start}) * {$step} < 0) { throw new \\RuntimeException('Clarity: range step moves away from end, would produce an infinite loop ({$srcLabel})'); }";
            }

            $rangeLines[] = "for ({$itemPhpVar} = {$start}; {$itemPhpVar} {$cmp} {$end}; {$itemPhpVar} += {$step}):";

            // A range loop accepts `if` too. It wraps the body, so it is evaluated
            // per iteration exactly as in the foreach form.
            $rangeFilter = isset($m[7]) && trim($m[7]) !== ''
                ? $this->withLocation(fn() => $this->tokenizer->processCondition(trim($m[7])), $sourcePath, $tplLine)
                : null;

            $this->forStack[\array_key_last($this->forStack)]['filtered'] = $rangeFilter !== null;

            if ($rangeFilter !== null) {
                $rangeLines[] = 'if (' . $rangeFilter . '):';
            }

            return implode("\n", $rangeLines);
        }

        // Standard foreach — evaluate list in the current (outer) scope first.
        //
        // compileIterable() appends `?? []` when the subject is a bare name under the
        // lax rule, which yields zero iterations for an absent or null list. Chains
        // and filter expressions keep their own error handling.
        $listExpr = $this->withLocation(
            fn() => $this->tokenizer->compileIterable(trim($m[3])),
            $sourcePath,
            $tplLine
        );

        $firstName = trim($m[1]);
        $hasSecond = isset($m[2]) && $m[2] !== '';

        // The two-variable form is (key, value), so the FIRST name binds the key
        // and the SECOND binds the value. With a single name it is the value,
        // matching {% for item in items %}.
        $keyTplName  = $hasSecond ? $firstName : null;
        $itemTplName = $hasSecond ? trim($m[2]) : $firstName;

        /** @var array<string, array{var: string|null, dyn: bool}> $restore */
        $restore = [];
        foreach ([$keyTplName, $itemTplName] as $tplName) {
            if ($tplName === null || isset($restore[$tplName])) {
                continue;
            }
            $this->bindDynamicVar($tplName, $restore);
        }

        $this->forStack[] = [
            'type'       => 'foreach',
            'restore'    => $restore,
            'ifDepth'    => $this->ifDepth,
            'headerLine' => -1,
            'hasElse'    => false,
            'filtered'   => false,
            'level'      => -1,
        ];

        // A later `{% else %}` appends the flag assignment to this loop's header
        // line; see compileElse().  Until then the header is exactly what it
        // would have been without for-else support.
        $this->forHeaderPending = true;
        $this->forStack[\array_key_last($this->forStack)]['level'] = $this->pushBreakLevel('foreach');

        $header = $keyTplName !== null
            // PHP's foreach binding is (key => value), so the key variable goes on the left. The template wrote (key, value), matching that order.
            ? "foreach ({$listExpr} as \${$keyTplName} => \${$itemTplName}):"
            : "foreach ({$listExpr} as \${$itemTplName}):";

        // `{% for x in y if cond %}`: the condition is evaluated PER ITERATION,
        // wrapping the body, which is what Twig 2 did too (`IfNode` around the
        // body inside the `foreach`). The reading order then matches the code:
        // "for each x in y, where cond". `{% elsefor %}` fires when the body never
        // rendered, which is now unambiguous.
        $filter = isset($m[7]) && trim($m[7]) !== ''
            ? $this->withLocation(fn() => $this->tokenizer->processCondition(trim($m[7])), $sourcePath, $tplLine)
            : null;

        $this->forStack[\array_key_last($this->forStack)]['filtered'] = $filter !== null;

        return $filter === null ? $header : $header . ' if (' . $filter . '):';
    }

    /**
     * The innermost open `{% for %}` that a branch tag at the CURRENT if-depth
     * belongs to, or null when the branch belongs to an `{% if %}`.
     *
     * Depth is what disambiguates the two meanings of `{% else %}`: a loop
     * opened inside an if has a HIGHER if-depth than that if, so an `{% else %}`
     * at the if's own depth still closes the if and leaves a `{% for %} …
     * {% else %}` pair intact.  Returns the stack index, not the entry, so the
     * caller can patch the entry in place.
     */
    private function innermostLoopAtCurrentDepth(): ?int
    {
        $index = \count($this->forStack) - 1;
        if ($index < 0) {
            return null;
        }

        return $this->forStack[$index]['ifDepth'] === $this->ifDepth ? $index : null;
    }

    /**
     * Compile `{% if expr %}` and remember the new nesting depth.
     */
    private function compileIf(string $rest, string $sourcePath, int $tplLine): string
    {
        $this->assertNestingAllowed($sourcePath, $tplLine);

        $this->ifDepth++;
        return 'if (' . $this->withLocation(fn() => $this->tokenizer->processCondition($rest), $sourcePath, $tplLine) . '):';
    }

    /**
     * Fail closed before a construct makes the recursion unbounded.
     *
     * The compiler is recursive (`compileSourceInto` → directive → …), so nesting
     * is bounded only by what PHP allows. Without a limit a hostile or generated
     * template can exhaust memory, and the error is `memory exhausted` from inside
     * the compiler rather than a template diagnostic. Volt bounds this too, at 99
     * Lemon stack entries; 128 is comfortably above any real template (the deepest
     * in this project is 4) and far below the point where memory becomes an issue.
     */
    private function assertNestingAllowed(string $sourcePath, int $tplLine): void
    {
        $depth = \max(
            $this->ifDepth + \count($this->forStack),
            \count($this->compileStack),
            \count($this->directiveStack),
            \count($this->macroExpansionStack) + \count($this->callerStack),
            \count($this->switchStack),
            \count($this->autoEscapeStack),
        );

        if ($depth >= self::MAX_NESTING) {
            throw new ClarityException(
                'Template nesting is too deep: the limit is ' . self::MAX_NESTING
                    . ' nested constructs. Simplify the template or split it into includes.',
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }
    }

    /**
     * Compile `{% elseif expr %}`.
     *
     * Refused when the innermost open construct is a loop at the current depth,
     * because a loop has no second branch. The refusal is a compile-time message
     * that names the template line, not a PHP parse error.
     */
    private function compileElseIf(string $rest, string $sourcePath, int $tplLine): string
    {
        if ($this->innermostLoopAtCurrentDepth() !== null) {
            throw new ClarityException(
                "'{% elseif %}' is not valid in a '{% for %}' loop; use '{% else %}' followed by '{% if %}'.",
                $sourcePath,
                $tplLine
            );
        }

        $this->assertNoCustomConstructOpen('elseif', $sourcePath, $tplLine);

        return 'elseif (' . $this->withLocation(fn() => $this->tokenizer->processCondition($rest), $sourcePath, $tplLine) . '):';
    }

    /**
     * Compile `{% else %}`.
     *
     * Inside a loop, `{% else %}` can belong to the loop or to an `{% if %}`
     * nested in it. If the innermost open construct is the loop, it means the
     * sequence was empty. Otherwise it is the ordinary conditional fallback.
     * {@see innermostLoopAtCurrentDepth()} tells the two apart.
     *
     * A for-else is compiled by making the loop header record whether it
     * iterated, closing the loop, and opening an `if` on the negation. PHP has no
     * `for … else`, so the loop is rewritten this way. The closing keyword depends
     * on the loop type, so `{% endfor %}` emits it, guided by the entry's
     * `hasElse` marker.
     *
     * @param array $lines Accumulator, needed to patch the loop's header line.
     */
    private function compileElse(string $sourcePath, int $tplLine, array &$lines): string
    {
        $index = $this->innermostLoopAtCurrentDepth();
        if ($index === null) {
            $this->assertNoCustomConstructOpen('else', $sourcePath, $tplLine);

            return 'else:';
        }

        return $this->compileLoopElse($index, $sourcePath, $tplLine, $lines);
    }

    /**
     * Compile `{% elsefor %}`: the loop's zero-iteration branch, unambiguously.
     *
     * `{% else %}` must be depth-disambiguated because it is also the `if`'s
     * fallback (see {@see innermostLoopAtCurrentDepth()}). `{% elsefor %}` cannot
     * be: it only ever means the loop, so it also works directly inside a nested
     * `{% if %}` where `{% else %}` would belong to that `if`.
     *
     * Volt has this keyword; Twig does not.
     */
    private function compileElseFor(string $sourcePath, int $tplLine, array &$lines): string
    {
        $index = \count($this->forStack) - 1;

        if ($index < 0) {
            throw new ClarityException(
                "'{% elsefor %}' is only valid inside a '{% for %}' loop.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        // The loop must be the innermost OPEN construct. Its else branch is emitted
        // by closing the loop, so an `{% if %}` left open inside the body would be
        // closed after the loop — invalid PHP. `{% elsefor %}` still cannot be
        // ambiguous (it only ever means the loop), so this is a placement rule, not
        // a disambiguation one.
        if ($this->forStack[$index]['ifDepth'] !== $this->ifDepth) {
            throw new ClarityException(
                "'{% elsefor %}' must come after the '{% endif %}' of any conditional in the loop body.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        return $this->compileLoopElse($index, $sourcePath, $tplLine, $lines);
    }

    /**
     * Rewrite a loop header so it records whether it ran, and open the else branch.
     *
     * PHP has no `for … else`, so the header gets a flag assignment before and
     * inside it, the loop is closed here, and an `if` on the negation opens the
     * branch. `{% endfor %}` emits the matching `endif;`.
     *
     * @param int $index Index of the loop in {@see $forStack}.
     */
    private function compileLoopElse(int $index, string $sourcePath, int $tplLine, array &$lines): string
    {
        $entry = $this->forStack[$index];
        if ($entry['hasElse']) {
            throw new ClarityException(
                "'{% for %}' may only take one '{% else %}' or '{% elsefor %}' branch.",
                $sourcePath,
                $tplLine
            );
        }

        // Rewrite the loop header, the only emitted line this touches. A loop
        // without an else is left unchanged, and no line is inserted, so the
        // source map needs no renumbering.
        //
        // The flag is initialised before the loop as well as set inside it. A
        // nested loop re-entered by an outer iteration then starts each pass with
        // a clean flag instead of inheriting `true` from the previous pass.
        $flag = self::INTERNAL_PREFIX . 'e' . $this->forElseSeq++;
        $lines[$entry['headerLine']] =
            '$' . $flag . ' = false; '
                . $lines[$entry['headerLine']]
                . ' $' . $flag . ' = true;';

        $this->forStack[$index]['hasElse'] = true;

        // The loop variables must not be visible in the else branch, so restore
        // the bindings the loop introduced here rather than at `{% endfor %}`.
        $this->restoreLoopVars($entry['restore']);

        // The loop is closed HERE rather than at `{% endfor %}`: the else body
        // follows immediately, so the `if` on the flag has to open now. A filtered
        // body needs its own `endif;` first, or the filter would swallow the else
        // branch and leave the loop open.
        $close = $entry['type'] === 'for' ? 'endfor;' : 'endforeach;';
        $filterClose = $entry['filtered'] ? 'endif;' : '';

        // The PHP loop is closed, so its `break` level ends here: `{% break %}` in
        // the else branch must be refused, and a level must not count it.
        $this->popBreakLevel($entry['level']);

        return $filterClose . $close . ' if (!$' . $flag . '):';
    }

    /**
     * Compile `{% endif %}` and forget the matching if.
     */
    private function compileEndIf(string $sourcePath, int $tplLine): string
    {
        if ($this->ifDepth === 0) {
            $this->assertNoCustomConstructOpen('endif', $sourcePath, $tplLine);
        }

        if ($this->ifDepth > 0) {
            $this->ifDepth--;
        }

        return 'endif;';
    }

    /**
     * Compile `{% endfor %}` into the closing keyword(s) of the matching loop.
     */
    private function compileEndFor(string $sourcePath, int $tplLine): string
    {
        $entry = array_pop($this->forStack);
        if ($entry === null) {
            throw new ClarityException("Unexpected 'endfor' without matching 'for'", $sourcePath, $tplLine);
        }

        // A for-else already restored the bindings when it opened its else branch.
        if (!$entry['hasElse']) {
            $this->restoreLoopVars($entry['restore']);
        }

        // A for-else popped the level when it closed the loop; popping again here
        // would drop an enclosing construct's level.
        if (!$entry['hasElse']) {
            $this->popBreakLevel($entry['level']);
        }

        $close = $entry['type'] === 'for' ? 'endfor;' : 'endforeach;';

        // A filtered loop body was opened with an extra `if (…):`. Both closers are
        // emitted here, in stack order: the filter's `endif;` first, then the
        // loop's own `endfor;`. When the loop also has an else branch, `{% else %}`
        // already closed both and emitted `if (!$flag):`, so only that branch's
        // `endif;` is left — a second one would close the enclosing block.
        $filterClose = $entry['filtered'] ? 'endif;' : '';

        if ($entry['hasElse']) {
            return 'endif;';
        }

        return $filterClose . $close;
    }

    /**
     * Record the PHP `break` level a newly opened loop or switch occupies and
     * return it.
     *
     * `switch` and loops share ONE numbering in PHP, which is what makes
     * `{% break 2 %}` from inside a switch leave the enclosing loop. Keeping the
     * same list here means the number a template writes is the number PHP counts.
     *
     * @return int The 1-based level, so it can be validated and popped again.
     */
    private function pushBreakLevel(string $kind): int
    {
        $this->breakLevel[] = $kind;

        return \count($this->breakLevel);
    }

    /**
     * Remove the level a closed construct occupied, verifying it is the innermost.
     *
     * A mismatch means the compiler emitted closers out of order; failing here is
     * better than silently numbering later loops against a stale list.
     */
    private function popBreakLevel(int $level): void
    {
        $top = \array_pop($this->breakLevel);

        if ($top === null || \count($this->breakLevel) !== $level - 1) {
            throw new \LogicException(
                'Clarity internal error: break-level stack out of order while closing a construct.'
            );
        }
    }

    /**
     * Undo the compile-scope bindings a loop introduced, so code after the loop
     * resolves those names through the render scope again.
     *
     * @param array<string, array{var: string|null, dyn: bool}> $restore name → previous binding
     */
    private function restoreLoopVars(array $restore): void
    {
        foreach ($restore as $name => $old) {
            if ($old['var'] === null) {
                unset($this->localVars[$name]);
            } else {
                $this->localVars[$name] = $old['var'];
            }

            if ($old['dyn']) {
                $this->dynamicBindings[$name] = true;
            } else {
                unset($this->dynamicBindings[$name]);
            }
        }

        $this->tokenizer->setLocalVars($this->localVars);
        $this->tokenizer->setDynamicBindings($this->dynamicBindings);
    }

    /**
     * Bind one name to a PHP local that is NOT a `$__c_va` entry — a loop
     * variable or a macro parameter.  Those are the names a `vars()` snapshot has
     * to gather explicitly (see {@see Compiler::$dynamicBindings}).
     *
     * `$restore` collects what to put back when the binding ends — the previous
     * local binding, and whether the name was a dynamic binding before — so a
     * nested loop over the same name restores the outer one rather than dropping
     * it.
     *
     * @param array<string, array{var: string|null, dyn: bool}> $restore
     * @param int|null $tplLine Line of the directive, passed through to the
     *                          name validation so a bad name points at it.
     */
    private function bindDynamicVar(string $name, array &$restore, ?int $tplLine = null): void
    {
        // Same validation a `{% set %}` target gets: the name must be a real
        // identifier, must not be `__c_`-prefixed, and must not be `$this`.
        $this->assertBindableName($name, $name, $tplLine);

        $restore[$name] = [
            'var' => $this->localVars[$name] ?? null,
            'dyn' => isset($this->dynamicBindings[$name]),
        ];

        $this->localVars[$name]        = '$' . $name;
        $this->dynamicBindings[$name] = true;
        $this->tokenizer->setLocalVars($this->localVars);
        $this->tokenizer->setDynamicBindings($this->dynamicBindings);
    }

    /**
     * Index in $lines of the most recently appended line.
     *
     * The accumulator holds every statement emitted so far, so an earlier line
     * can be patched by its index.
     */
    private function currentLineIndex(array &$lines): int
    {
        return \count($lines) > 0 ? \array_key_last($lines) : 0;
    }

    // -------------------------------------------------------------------------
    // Switch
    // -------------------------------------------------------------------------

    /**
     * Compile `{% switch expr %}`.
     *
     * PHP's alternative syntax is used, so the body is ordinary markup:
     *
     *     switch (<expr>): ?><?php case 1: ?>…<?php endswitch;
     *
     * A PHP `switch` body must begin with a `case` or `default`, and any output
     * before the first label is a fatal. That is a real trap in Volt, which emits
     * the text and lets PHP fail. Here it is caught at compile time instead, with
     * a template line.
     */
    private function compileSwitch(string $rest, string $sourcePath, int $tplLine): string
    {
        $this->assertNestingAllowed($sourcePath, $tplLine);

        $expr = $this->withLocation(
            fn() => $this->tokenizer->processCondition(trim($rest)),
            $sourcePath,
            $tplLine
        );

        $this->switchStack[] = ['labels' => 0, 'tplLine' => $tplLine, 'level' => $this->pushBreakLevel('switch')];

        // `switch` opens a PHP block, so a `break` inside it is legal.
        return 'switch (' . $expr . '):';
    }

    /**
     * Compile `{% case expr %}`.
     */
    private function compileCase(string $rest, string $sourcePath, int $tplLine): string
    {
        if ($this->switchStack === []) {
            throw new ClarityException(
                "'{% case %}' without a matching '{% switch %}'.",
                $sourcePath,
                $tplLine
            );
        }

        $expr = $this->withLocation(
            fn() => $this->tokenizer->processCondition(trim($rest)),
            $sourcePath,
            $tplLine
        );

        $this->switchStack[\array_key_last($this->switchStack)]['labels']++;

        return 'case ' . $expr . ':';
    }

    /**
     * Compile `{% default %}`.
     */
    private function compileSwitchDefault(string $sourcePath, int $tplLine): string
    {
        if ($this->switchStack === []) {
            throw new ClarityException(
                "'{% default %}' without a matching '{% switch %}'.",
                $sourcePath,
                $tplLine
            );
        }

        $this->switchStack[\array_key_last($this->switchStack)]['labels']++;

        return 'default:';
    }

    /**
     * Compile `{% endswitch %}`.
     */
    private function compileEndSwitch(string $sourcePath, int $tplLine): string
    {
        $entry = \array_pop($this->switchStack);

        if ($entry === null) {
            throw new ClarityException(
                "'{% endswitch %}' without a matching '{% switch %}'.",
                $sourcePath,
                $tplLine
            );
        }

        // A switch with no label at all is a PHP fatal; report it here instead.
        if ($entry['labels'] === 0) {
            throw new ClarityException(
                "A '{% switch %}' needs at least one '{% case %}' or '{% default %}'.",
                $sourcePath,
                $entry['tplLine']
            );
        }

        $this->popBreakLevel($entry['level']);

        return 'endswitch;';
    }

    /**
     * Compile `{% set %}` with one or more assignments, each of which may be
     * compound (`+=`, `-=`, `*=`, `/=`) or a plain `=`.
     *
     * Split on top-level commas so a comma inside a call, a literal or a string is
     * not an assignment separator: `{% set a = max(1, 2), b = "x,y" %}`.
     */
    private function compileSetList(string $rest, string $sourcePath, int $tplLine): string
    {
        $assignments = $this->splitSetAssignments($rest);

        if ($assignments === []) {
            throw new ClarityException("Malformed set directive: 'set'", $sourcePath, $tplLine);
        }

        $lines = [];
        foreach ($assignments as $assignment) {
            $lines[] = $this->compileSet($assignment, $sourcePath, $tplLine);
        }

        return \implode(' ', $lines);
    }

    /**
     * Split a `{% set %}` body on top-level commas.
     *
     * Bracket depth and string literals are tracked, so `{a: 1, b: 2}` and
     * `"x,y"` stay inside one assignment.
     *
     * @return list<string>
     */
    private function splitSetAssignments(string $rest): array
    {
        $parts    = [];
        $depth    = 0;
        $start    = 0;
        $len      = \strlen($rest);
        $quote    = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $rest[$i];

            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
                continue;
            }

            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
                continue;
            }

            if ($ch === ',' && $depth === 0) {
                $parts[] = \trim(\substr($rest, $start, $i - $start));
                $start   = $i + 1;
            }
        }

        $tail = \trim(\substr($rest, $start));
        if ($tail !== '') {
            $parts[] = $tail;
        }

        return \array_values(\array_filter($parts, static fn(string $p): bool => $p !== ''));
    }

    /**
     * Compile one `{% set %}` assignment to PHP.
     *
     * Accepts a plain `=` and the compound forms `+=`, `-=`, `*=`, `/=`. A regex
     * anchored on the operator keeps `a += b` from being read as `a +` `= b`.
     */
    private function compileSet(string $rest, string $sourcePath, int $tplLine): string
    {
        // Match the operator EXPLICITLY, longest first, so `+=` is not split into
        // `+` and `=`. The lvalue and expression are then taken from the groups.
        $pattern = '/^\s*(.+?)\s*(\+=|-=|\*=|\/=|=)\s*(.+)$/s';

        if (\preg_match($pattern, $rest, $m) !== 1) {
            throw new ClarityException("Malformed set directive: 'set {$rest}'", $sourcePath, $tplLine);
        }

        [, $target, $operator, $expression] = $m;

        // Validate the ROOT of the lvalue, not its segments: `items[0].name` is a
        // legitimate target, but its root still has to be bindable. Without this
        // check, `{% set this = … %}` reached PHP and failed with a fatal error,
        // and `{% set __c_fn = … %}` replaced the callable registry for the rest
        // of the render.
        if (!\preg_match('/^\$?([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)/', \trim($target), $rootMatch)) {
            throw new ClarityException("Invalid assignment target: '{$target}'", $sourcePath, $tplLine);
        }
        $this->assertBindableName($rootMatch[1], $rootMatch[1], $tplLine);

        $lvalue = $this->withLocation(fn() => $this->tokenizer->processLvalue($target), $sourcePath, $tplLine);
        $rvalue = $this->withLocation(fn() => $this->tokenizer->processCondition(\trim($expression)), $sourcePath, $tplLine);

        return "{$lvalue} {$operator} {$rvalue};";
    }
    private const RE_INCLUDE = '/^["\']([^"\']+)["\']\s*$/';

    /** Maximum nested template constructs before the compile fails closed. */
    private const MAX_NESTING = 128;

    /**
     * Compile {% include "name" %} by recursively compiling the included template
     * and writing its output directly into $outLines, preserving source-map
     * accuracy (no double-counting of PHP lines).
     *
     * @param string $rest        Everything after the 'include' keyword.
     * @param string $currentName Logical name of the including template.
     * @param int    $tplLine     Template line of the include directive.
     * @param array  $outLines    Accumulator to write the compiled lines into (mutated).
     */
    private function compileInclude(string $rest, string $currentName, int $tplLine, array &$outLines): string
    {
        if (!\preg_match(self::RE_INCLUDE, trim($rest), $m)) {
            throw new ClarityException("Malformed include directive: 'include {$rest}'", $currentName, $tplLine);
        }

        $includeName = $this->resolveLogicalName($m[1], $currentName);

        if (\in_array($includeName, $this->compileStack, true)) {
            $chain = [...$this->compileStack, $includeName];
            throw new ClarityException(
                'Recursive static include detected: ' . \implode(' -> ', $chain),
                $currentName,
                $tplLine
            );
        }

        $includeSource = $this->withLocation(
            fn() => $this->readWithDep($includeName),
            $currentName,
            $tplLine
        );
        $includeSource = $this->resolveExtends($includeSource, $includeName);
        $this->extractMacros($includeSource, $includeName);

        // Inline directly into the caller's accumulator so PHP line counts remain
        // contiguous and each line is attributed to the correct source file.
        $this->compileSourceInto($includeSource, $includeName, $outLines);
        return '';
    }
}

<?php

namespace Clarity\Engine\Compiler;

use Clarity\ClarityException;
use Clarity\Engine\Tokenizer;

/**
 * Extracted from Clarity\Engine\Compiler to keep each file small. See that class for docs.
 */
trait BodyCompilerTrait
{

    // -------------------------------------------------------------------------
    // Code generation
    // -------------------------------------------------------------------------

    /**
     * Compile a (already-merged) template source to PHP render-body code.
     *
     * The tokenizer outlives a single compilation — the compiler is reused — so
     * the script-position scan is reset here, at the one top-level entry point.
     * Without it a template ending inside `<script>` would make the next
     * template's first interpolation look like it sits in a script. Inlined
     * includes and macros deliberately do NOT reset: they continue the body they
     * are spliced into, exactly as the escaping context already does.
     *
     * @param string $source     Merged template source.
     * @param string $sourcePath Absolute path (for error reporting and source-map file tagging).
     * @return string PHP statements that form the body of render().
     */
    private function compileSource(string $source, string $sourcePath): string
    {
        $this->tokenizer->resetEscapeScan();

        $lines = [];
        $this->compileSourceInto($source, $sourcePath, $lines);
        return implode("\n", $lines);
    }

    /**
     * Compile a template source into the provided $lines accumulator, updating
     * the shared $phpLine counter and $sourceMap in-place.
     *
     * Includes are inlined directly here (rather than returning a string) to
     * avoid double-counting PHP lines in the source map.
     *
     * @param string $source     Template source (already merged with extends/blocks).
     * @param string $sourcePath Absolute path of the template being compiled.
     * @param array  $lines      Accumulator for generated PHP code lines (mutated).
     */
    private function compileSourceInto(string $source, string $sourcePath, array &$lines): void
    {
        if (\in_array($sourcePath, $this->compileStack, true)) {
            $chain = [...$this->compileStack, $sourcePath];
            throw new ClarityException(
                'Recursive static include detected: ' . \implode(' -> ', $chain),
                $sourcePath
            );
        }

        $this->compileStack[] = $sourcePath;
        $this->extractPhpBlocks($source);
        // 0, not 1: the scanner knows the real line for an unclosed tag and
        // carries it on the exception. Passing a line here would overwrite it.
        $segments = $this->withLocation(
            fn() => $this->tokenizer->tokenize($source),
            $sourcePath,
            0
        );

        // Type of the segment immediately PRECEDING the current one, in source
        // order. Only the TEXT case reads it, to apply the post-tag rule below.
        $prevType = null;

        try {
            foreach ($segments as $seg) {
                $tplLine = $seg[Tokenizer::KEY_LINE];
                [$mappedSourcePath, $mappedTplLine] = $this->resolveSegmentSource($sourcePath, $tplLine);

                switch ($seg[Tokenizer::KEY_TYPE]) {
                    case Tokenizer::TEXT:
                        $rawText = $seg[Tokenizer::KEY_CONTENT];
                        if ($rawText === '') {
                            break;
                        }

                        // A PHP `switch` body must start with a label: any output
                        // between `{% switch %}` and the first `{% case %}` is a
                        // fatal. Volt lets PHP raise it; here it is a template
                        // error at the author's line.
                        if ($this->switchStack !== []
                            && $this->switchStack[\array_key_last($this->switchStack)]['labels'] === 0
                        ) {
                            if (\trim($rawText) !== '') {
                                throw new ClarityException(
                                    "Output is not allowed between '{% switch %}' and the first "
                                        . "'{% case %}' or '{% default %}': a switch body must begin with a label.",
                                    $mappedSourcePath,
                                    $mappedTplLine
                                );
                            }

                            // Whitespace only: drop it, since PHP still refuses it.
                            break;
                        }
                        // Update escaping context based on <script>/<style> boundaries.
                        // (Uses the RAW text: this is a context question, not an
                        // output question, so the post-tag rule must not affect it.)
                        $this->updateContextFromText($rawText);

                        // Track whether a following expression sits inside a JS
                        // string literal, so `js` context can tell `"{{ x }}"` from
                        // `{{ x }}`. Also raw text, for the same reason.
                        $this->tokenizer->advanceEscapeScan($rawText);

                        // A text segment that directly follows a {% … %} or {# … #}
                        // tag loses ONE leading line break — see the method docblock
                        // for why, and for why {{ … }} is deliberately excluded.
                        $text = $rawText;
                        if ($prevType === Tokenizer::BLOCK || $prevType === Tokenizer::COMMENT) {
                            $text = self::stripOneLineBreakAfterTag($text);
                        }
                        if ($text === '') {
                            break;
                        }
                        $this->addPhpLines(
                            $lines,
                            $this->textToPhp($text),
                            $mappedTplLine,
                            $mappedSourcePath
                        );
                        break;

                    case Tokenizer::COMMENT:
                        $this->processComment($seg[Tokenizer::KEY_CONTENT], $tplLine);
                        break;

                    case Tokenizer::OUTPUT:
                        $phpExpr = $this->withLocation(
                            fn() => $this->tokenizer->processExpression(
                                $seg[Tokenizer::KEY_CONTENT]
                            ),
                            $mappedSourcePath,
                            $mappedTplLine
                        );
                        $this->addPhpLines(
                            $lines,
                            "echo {$phpExpr};",
                            $mappedTplLine,
                            $mappedSourcePath
                        );
                        break;

                    case Tokenizer::BLOCK:
                        $blockContent = $seg[Tokenizer::KEY_CONTENT];
                        if (isset($this->phpBlockBodies[$blockContent])) {
                            $phpBlock = $this->phpBlockBodies[$blockContent];
                            $this->addPhpBlockLines(
                                $lines,
                                $phpBlock['body'],
                                $mappedTplLine + $phpBlock['offset'],
                                $mappedSourcePath
                            );
                            break;
                        }
                        $compiled = $this->compileBlock(
                            $blockContent,
                            $mappedSourcePath,
                            $mappedTplLine,
                            $lines
                        );
                        if ($compiled !== '') {
                            $this->addPhpLines(
                                $lines,
                                $compiled,
                                $mappedTplLine,
                                $mappedSourcePath
                            );
                        }
                        // A `{% for %}` header is the last line just emitted.  Its index
                        // is kept so that a later `{% else %}` can patch in the flag name
                        // that marks iteration; see compileElse().
                        if ($this->forHeaderPending) {
                            $this->forHeaderPending = false;
                            $top = \count($this->forStack) - 1;
                            if ($top >= 0 && $this->forStack[$top]['headerLine'] === -1) {
                                $this->forStack[$top]['headerLine'] = $this->currentLineIndex($lines);
                            }
                        }
                        break;
                }

                $prevType = $seg[Tokenizer::KEY_TYPE];
            }
        } finally {
            \array_pop($this->compileStack);
        }
    }

    /**
     * Compile `{% do expr %}`: evaluate for side effects, print nothing.
     *
     * A statement position, so it is a plain `expr;`. The sandbox rules still
     * decide what the expression may call.
     */
    private function compileDo(string $rest, string $sourcePath, int $tplLine): string
    {
        if (\trim($rest) === '') {
            throw new ClarityException(
                "'{% do %}' needs an expression, as in '{% do counter.increment() %}'.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        return $this->withLocation(
            fn() => $this->tokenizer->processCondition(\trim($rest)) . ';',
            $sourcePath,
            $tplLine
        );
    }

    /**
     * Compile `{% autoescape true|false %}`, opening a block.
     *
     * Only the AUTOMATIC wrapper is affected: `|> raw` still emits verbatim,
     * `|> escape` still escapes, and denying the `escapeHtml` policy rule still
     * means no automatic escaping anywhere. That is why the flag lives on the
     * tokenizer next to the marker logic rather than in the policy.
     *
     * Nestable: the previous value is stacked and restored by the closer.
     */
    private function compileAutoEscapeOpen(string $rest, string $sourcePath, int $tplLine): string
    {
        $flag = \strtolower(\trim($rest));

        if ($flag !== 'true' && $flag !== 'false') {
            throw new ClarityException(
                "'{% autoescape %}' needs 'true' or 'false', as in '{% autoescape false %}'.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        $this->autoEscapeStack[] = $this->tokenizer->getAutoEscapeOverride();
        $this->tokenizer->setAutoEscapeOverride($flag === 'true');

        return '';
    }

    /**
     * Compile `{% endautoescape %}`, restoring the enclosing decision.
     */
    private function compileAutoEscapeClose(string $sourcePath, int $tplLine): string
    {
        if ($this->autoEscapeStack === []) {
            throw new ClarityException(
                "'{% endautoescape %}' without a matching '{% autoescape %}'.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        $this->tokenizer->setAutoEscapeOverride(\array_pop($this->autoEscapeStack));

        return '';
    }

    /**
     * Compile `{% break %}` / `{% continue %}`, with an optional PHP break level.
     *
     * `{% break %}` / `{% continue %}` bind to the innermost PHP loop, because
     * Clarity emits `foreach`/`for` directly for `{% for %}` and never wraps a loop
     * body in a closure.
     *
     * An optional LEVEL extends them to outer constructs, exactly as in PHP:
     * `{% break 2 %}` leaves two levels. Levels matter because `{% switch %}` also
     * occupies one — `{% break %}` inside a switch only leaves the switch, so
     * leaving the loop from a `case` needs `{% break 2 %}`:
     *
     * ```twig
     * {% for row in rows %}
     *   {% switch row.type %}
     *     {% case "stop" %}{% break 2 %}{% endcase %}
     *   {% endswitch %}
     * {% endfor %}
     * ```
     *
     * The level is validated here, at compile time, because every way it can be
     * wrong is a PHP **compile** fatal that no runtime handler can catch:
     * a non-literal operand ("with non-integer operand is no longer supported"),
     * `0` or a float ("accepts only positive integers"), and a level deeper than
     * the open constructs ("Cannot 'break' N levels"). All three would point at
     * the generated cache file instead of the template.
     *
     * Outside a loop the tag is a template error. PHP would otherwise accept a
     * bare `break;` and silently leave the render method.
     *
     * A loop's `{% else %}` branch counts as outside: by then the PHP loop has
     * already been closed (`endforeach; if (!iterated):`), so a `break` there has
     * no loop to bind to and is a fatal.
     */
    private function compileLoopControl(
        string $keyword,
        string $rest,
        string $sourcePath,
        int $tplLine
    ): string {
        // A loop's `{% else %}` branch is outside the PHP loop: `{% else %}`
        // closes it and opens an `if`, so a `break` there has nothing to bind to.
        // The guard has to check BOTH that a loop is open and that it is not in
        // its else branch.
        $loop   = $this->forStack === [] ? null : $this->forStack[\array_key_last($this->forStack)];
        $inLoop = $loop !== null && !$loop['hasElse'];

        // A `switch` also satisfies PHP's loop/switch rule for `break`. `continue`
        // inside a switch warns in PHP (it behaves as `break`), so only `break` is
        // accepted there.
        $inSwitch = $this->switchStack !== [] && $keyword === 'break';

        if (!$inLoop && !$inSwitch) {
            throw new ClarityException(
                "'{% " . $keyword . " %}' is only valid inside a '{% for %}' loop"
                    . ($keyword === 'break' ? " or a '{% switch %}'." : '.'),
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        $level = $this->compileBreakLevel($keyword, $rest, $sourcePath, $tplLine);

        // A loop whose body is under a `{% for … if %}` filter closes with an
        // `endif;` before the loop. `break`/`continue` leave the loop itself, not
        // the filter, so they behave identically there — no special case needed.
        return $level === 1 ? $keyword . ';' : $keyword . ' ' . $level . ';';
    }

    /**
     * Validate and return the break level written on `{% break %}` / `{% continue %}`.
     *
     * Returns 1 for the bare form. The value must be a bare positive integer
     * literal (PHP rejects an expression, a float or a numeric string), and it must
     * not reach past the open constructs, because PHP resolves the level by
     * counting enclosing loops and switches at COMPILE time.
     */
    private function compileBreakLevel(
        string $keyword,
        string $rest,
        string $sourcePath,
        int $tplLine
    ): int {
        $rest = \trim($rest);

        if ($rest === '') {
            return 1;
        }

        if (\preg_match('/^[0-9]+$/', $rest) !== 1) {
            throw new ClarityException(
                "'{% {$keyword} {$rest} %}' needs a positive integer level, such as '{% {$keyword} 2 %}'."
                    . ($keyword === 'continue'
                        ? ' A level must be a literal because PHP resolves it at compile time.'
                        : ' A level must be a literal because PHP resolves it at compile time.'),
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        $level = (int) $rest;

        if ($level < 1) {
            throw new ClarityException(
                "'{% {$keyword} {$rest} %}' is not a valid level: PHP accepts only positive integers.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        $open = \count($this->breakLevel);

        if ($level > $open) {
            throw new ClarityException(
                "'{% {$keyword} {$level} %}' reaches past the " . $open . ' enclosing '
                    . ($open === 1 ? 'loop or switch' : 'loops or switches')
                    . ' — PHP would fail to compile. A \'{% switch %}\' counts as one level.',
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        // `continue N` must land on a loop, not a switch. PHP compiles it to a
        // `break` and warns ("targeting switch is equivalent to break 2"), which
        // the engine's error handler would turn into a render-time exception
        // pointing at generated code — or, under the lax rule, silently do the
        // wrong thing. Refuse it here instead.
        if ($keyword === 'continue') {
            $target = $this->breakLevel[$open - $level];

            if ($target === 'switch') {
                throw new ClarityException(
                    "'{% continue {$level} %}' targets a '{% switch %}' — PHP treats that as "
                        . "'break', not 'continue'. Continue the loop with '{% continue "
                        . ($level + 1) . " %}', or use '{% break {$level} %}' to leave the switch.",
                    $sourcePath,
                    $tplLine,
                    $this->templatePath($sourcePath)
                );
            }
        }

        return $level;
    }

    /**
     * Compile `{% caller %}`: inline the body the call site supplied.
     *
     * This is the slot mechanism. The body is inlined HERE, at the point the macro
     * wrote `{% caller %}` , so the macro decides where, whether and how often it
     * appears. It compiles in the caller's scope — it is the caller's code — but
     * sees the macro's parameters, because they are PHP locals already bound in the
     * surrounding inline expansion.
     *
     * A DIRECTIVE, not a function, for the same reason `{% parent %}` is one: it is
     * a compile-time textual splice, not a value. Spelling it `{{ caller() }}`
     * promised a value and could not deliver one — `{% set x = caller() %}`,
     * `{% if caller() %}`, `{{ caller() ~ "!" }}` and `{{ caller() |> upper }}` all
     * failed, the last three with a misleading "unregistered function" error. The
     * tag cannot be mistaken for an expression, so those misuses are impossible
     * rather than merely diagnosed.
     *
     * Unlike Twig there is no arity restriction: Twig binds `caller()` arguments
     * statically against what the `call` tag declared, which costs the ability to
     * use the macro's parameters directly. Clarity inlines, so the body simply sees
     * them — which is also why no argument is accepted here.
     *
     * A `{% call %}` with no body has no slot, so `{% caller %}` there is an error
     * rather than a silent no-op.
     */
    private function compileCallerSlot(string $rest, string $sourcePath, int $tplLine, array &$lines): string
    {
        if (\trim($rest) !== '') {
            throw new ClarityException(
                "'{% caller %}' takes no arguments: the slot body sees the macro's parameters "
                    . "directly, so there is nothing to pass. Write '{% caller %}'.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        if ($this->callerStack === []) {
            throw new ClarityException(
                "'{% caller %}' is only valid inside a macro invoked by a "
                    . "'{% call %}…{% endcall %}' that supplies a body.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        $slot = $this->callerStack[\array_key_last($this->callerStack)];

        $savedVars = $this->localVars;
        $savedDyn  = $this->dynamicBindings;

        try {
            $this->compileSourceInto($slot['body'], $slot['file'], $lines);
        } finally {
            $this->localVars       = $savedVars;
            $this->dynamicBindings = $savedDyn;
            $this->tokenizer->setLocalVars($savedVars);
            $this->tokenizer->setDynamicBindings($savedDyn);
        }

        return '';
    }

    /**
     * Compile `{% endcall %}`.
     */
    private function compileEndCall(string $sourcePath, int $tplLine): string
    {
        if ($this->callerStack === []) {
            throw new ClarityException(
                "'{% endcall %}' without a matching '{% call %}…{% endcall %}' block.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        \array_pop($this->callerStack);

        return '';
    }

    /**
     * Compile a captured `{% call … %}…{% endcall %}` slot.
     *
     * The macro is expanded with the slot pushed, so a `{% caller %}` reached
     * during that expansion inlines the caller's body. The slot is popped as soon as
     * the expansion ends, so `caller()` cannot leak into anything compiled later.
     */
    private function compileCallSlot(string $rest, string $sourcePath, int $tplLine, array &$lines): string
    {
        $slot = $this->callerSlots[\trim($rest)] ?? null;

        if ($slot === null) {
            throw new ClarityException(
                'Corrupt call slot: the body of this call could not be located.',
                $sourcePath,
                $tplLine
            );
        }

        if (!\preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\s*\((.*)\)\s*$/s', \trim($slot['call']), $m)) {
            throw new ClarityException(
                "Invalid macro call syntax: '{$slot['call']}'. Write {% call name(args) %}.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        $this->callerStack[] = ['body' => $slot['body'], 'file' => $slot['file'], 'line' => $slot['line']];

        try {
            // A slot body may itself contain `{% call %}…{% endcall %}`. The
            // top-level pre-scan never saw this text as part of the source, so its
            // nested slots are captured here, before the body is compiled.
            $body = $slot['body'];
            $this->extractCallerBodies($body, $slot['file']);
            $this->callerStack[\array_key_last($this->callerStack)]['body'] = $body;

            $this->compileMacroCall($m[1], $m[2], $sourcePath, $tplLine, $lines);
        } finally {
            \array_pop($this->callerStack);
        }
        return '';
    }

    private function processComment(string $content, int $tplLine): void
    {
        $inner = trim($content);
        if (preg_match(self::SOURCE_MARKER_RE, $inner, $m)) {
            $decoded = base64_decode($m[1], true);
            if ($decoded !== false && $decoded !== '') {
                $this->mappedSourcePath     = $decoded;
                $this->mappedSourceLineBase = (int) $m[2];
                $this->mappedMergedLineBase = $tplLine;
            }
            return;
        }

        if (str_starts_with($inner, '@context ')) {
            // Handle {# @context <name> #} hints.
            static $validContexts = [
                'html' => true,
                'js'   => true,
                'css'  => true
            ];
            $ctx = strtolower(trim(substr($inner, 9)));
            if (isset($validContexts[$ctx])) {
                $this->context = $ctx;
                $this->tokenizer->setEscapeContext($ctx);
            }
        }
    }

    /**
     * Compile a single {% … %} directive to PHP.
     *
     * @param string $content    Inner text of the {% … %} tag (trimmed), original case.
     * @param string $sourcePath Source file path for error messages.
     * @param int    $tplLine    Template line number for error messages.
     * @param array  $lines      Accumulator for generated PHP code lines (mutated).
     */
    private function compileBlock(
        string $content,
        string $sourcePath,
        int $tplLine,
        array &$lines
    ): string {
        if (\preg_match('/^parent\s*$/i', $content)) {
            throw new ClarityException(
                "'{% parent %}' is only valid inside an overriding child block.",
                $sourcePath,
                $tplLine
            );
        }

        // Split on first whitespace to get the keyword
        $parts = \preg_split(
            '/\s+/',
            $content,
            2
        );
        $keyword = \strtolower($parts[0]);
        $rest    = $parts[1] ?? '';

        return match ($keyword) {
            'if'     => $this->compileIf($rest, $sourcePath, $tplLine),
            'elseif' => $this->compileElseIf($rest, $sourcePath, $tplLine),
            'else'   => $this->compileElse($sourcePath, $tplLine, $lines),
            'elsefor' => $this->compileElseFor($sourcePath, $tplLine, $lines),
            'endif'  => $this->compileEndIf($sourcePath, $tplLine),
            'for'    => $this->compileFor($rest, $sourcePath, $tplLine),
            'endfor' => $this->compileEndFor($sourcePath, $tplLine),
            'switch'      => $this->compileSwitch($rest, $sourcePath, $tplLine),
            'case'        => $this->compileCase($rest, $sourcePath, $tplLine),
            'default'     => $this->compileSwitchDefault($sourcePath, $tplLine),
            'endswitch'   => $this->compileEndSwitch($sourcePath, $tplLine),
            'autoescape'      => $this->compileAutoEscapeOpen($rest, $sourcePath, $tplLine),
            'endautoescape'   => $this->compileAutoEscapeClose($sourcePath, $tplLine),
            'set'    => $this->compileSetList($rest, $sourcePath, $tplLine),
            // A well-formed definition never gets here: extractMacros() removes it
            // before tokenizing. What does is an unclosed one, or the removed
            // `@`-prefixed spelling.
            'macro'  => throw new ClarityException(
                $this->macroDefinitionError($rest),
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            ),
            // A macro call is dispatched here, not through the registry, so
            // `{% call name() %}` can never be captured by a registered directive.
            'call'   => $this->compileMacroCallTag($rest, $sourcePath, $tplLine, $lines),
            // `{% endcall %}` closes a call that supplied a caller body. The body
            // itself was compiled by the macro's `{% caller %}`; the tag only
            // pops the slot.
            'endcall' => $this->compileEndCall($sourcePath, $tplLine),
            // `{% caller %}` inlines the body the call site supplied. It is a
            // directive rather than a function because it is a compile-time splice,
            // not a value: the slot body is source text, compiled only here, so it
            // may run zero times or many. `{% parent %}` is the same kind of thing.
            'caller'  => $this->compileCallerSlot($rest, $sourcePath, $tplLine, $lines),
            // The sentinel that replaced a `{% call %}` with a caller body. It
            // expands the macro with the slot pushed, so `{% caller %}` can inline
            // the caller's body during that expansion.
            'call_slot' => $this->compileCallSlot($rest, $sourcePath, $tplLine, $lines),
            // `verbatim` / `endverbatim` are scanner-level markers: the body
            // between them is already a TEXT segment, so the tag itself emits
            // nothing. Emitting anything here would double up with that text.
            'verbatim', 'endverbatim'     => '',
            // extends/block/endblock/include are handled before this stage; if seen here → ignore
            'extends', 'block', 'endblock' => '',
            'include'                      => $this->compileInclude($rest, $sourcePath, $tplLine, $lines),
            // Loop control. Both bind to the innermost PHP `foreach`/`for`, which
            // is exactly the template loop they sit in, so no rewriting is needed.
            // The guard exists because outside a loop PHP would emit a bare
            // `break;` that either ends the render method or is a fatal — a
            // template-level diagnostic is far more useful.
            'break'                        => $this->compileLoopControl('break', $rest, $sourcePath, $tplLine),
            'continue'                     => $this->compileLoopControl('continue', $rest, $sourcePath, $tplLine),
            // `{% do expr %}` evaluates for side effects and prints nothing. The
            // sandbox's rules still apply to what it may call.
            'do'                           => $this->compileDo($rest, $sourcePath, $tplLine),
            // A `php` keyword that reaches code generation was NOT extracted by
            // extractPhpBlocks(): either the sandbox refused it, or the tag
            // carried no body.  A well-formed `{% php <code> %}` never gets here
            // -- extraction handles it.
            'php'                          => throw new ClarityException(
                !$this->policy->allows('rawPhp')
                    ? "'{% php %}' is not allowed by this policy. "
                        . "Grant the 'rawPhp' rule to allow it."
                    : "Empty '{% php %}' tag: it needs code, as in "
                        . "'{% php echo \$total; %}'.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            ),
            default                        => $this->registry->hasDirective($keyword)
            ? $this->compileRegistryDirective($keyword, $rest, $sourcePath, $tplLine, $lines)
            : throw new ClarityException(
                $this->macroCallSyntaxHint($content) ?? $this->directiveSyntaxHint($content)
                    ?? "Unknown directive '{$keyword}'",
                $sourcePath,
                $tplLine
            ),
        };
    }

    /**
     * Explain a known directive whose name is glued to its argument list, such as
     * `{% caller(1) %}`.
     *
     * The keyword splitter breaks on whitespace, so the whole tag reads as the
     * keyword and the dispatch sees an unknown name. Recovering the real keyword
     * turns a confusing "Unknown directive 'caller(1)'" into the actual rule.
     *
     * Returns null for a genuine unknown directive, so the ordinary message stands.
     */
    private function directiveSyntaxHint(string $content): ?string
    {
        if (\preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $content, $m) !== 1) {
            return null;
        }

        if (\strtolower($m[1]) !== 'caller') {
            return null;
        }

        return "'{% caller %}' takes no arguments: the slot body sees the macro's "
            . "parameters directly, so there is nothing to pass. Write '{% caller %}'.";
    }
}

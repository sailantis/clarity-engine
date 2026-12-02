<?php

namespace Clarity\Engine\Compiler;

use Clarity\ClarityException;
use Clarity\Engine\Tokenizer;

/**
 * Extracted from Clarity\Engine\Compiler to keep each file small. See that class for docs.
 */
trait DirectiveSupportTrait
{

    /**
     * Names a template may never BIND, because PHP itself cannot accept them as
     * an assignment target: `$this` and `$GLOBALS` both raise an UNCATCHABLE
     * fatal ("Cannot re-assign $this" / "Cannot re-assign $GLOBALS"), so they
     * have to be caught while compiling rather than while rendering.
     *
     * This is a syntax-validity list, not a security one.  Every other name —
     * superglobals included — is an ordinary template variable: in open mode
     * `_SERVER` resolves to the real superglobal exactly as raw PHP would, and
     * in sandbox mode it resolves inside `$__c_va` like any other name.
     */
    private const RESERVED_NAMES = ['this', 'GLOBALS'];

    /**
     * Validate a name a template wants to BIND (a `{% for %}` variable, or the
     * root of a `{% set %}` lvalue).
     *
     * Two rules, for two different reasons:
     *  - `__c_…` is the engine's own namespace in the render frame.  Binding one
     *    would clobber an internal for the rest of the render (a filter registry
     *    swapped out at line 3 breaks every filter after it), so it is refused in
     *    BOTH modes.  This is collision avoidance, not a boundary — open mode
     *    reaches the same internals through raw PHP anyway.
     *  - `$this` / `$GLOBALS` are PHP grammar, and fail uncatchably at runtime.
     *
     * Every other name is allowed, including `_SERVER` and the other
     * superglobals, and including ordinary `__foo` / `_c_foo` / `___foo` names.
     *
     * @param string   $name    Identifier, sigil already stripped.
     * @param string   $raw     Original spelling, for the error message.
     * @param int|null $tplLine Directive line, when known.
     */
    private function assertBindableName(string $name, string $raw, ?int $tplLine): void
    {
        // PHP's variable-name grammar, bytes 128-255 included — see
        // Tokenizer::isIdentifier().  Shared with the tokenizer so this method's
        // accepted set can never drift from what the scanner produces, which is
        // the set it will later resolve back out of the local-variable map.
        if (!Tokenizer::isIdentifier($name)) {
            $this->rejectVar("Invalid variable name: '{$raw}'", $tplLine);
        }

        if (\str_starts_with($name, self::INTERNAL_PREFIX)) {
            $this->rejectVar(
                "Variable names starting with '" . self::INTERNAL_PREFIX . "' are reserved for internal use.",
                $tplLine
            );
        }

        if (\in_array($name, self::RESERVED_NAMES, true)) {
            $this->rejectVar("Variable '{$name}' cannot be assigned to in a template.", $tplLine);
        }
    }

    /**
     * Register a local variable in the compile-time context.
     *
     * This is the extension point a custom directive uses to bind a variable it
     * emits itself. The name is a PHP local that nothing writes back into the
     * scope array, like a loop variable. It is also recorded as a dynamic
     * binding, so a `vars()` snapshot inside the directive's scope includes it.
     * If the same name is also stored in `$__c_va`, the snapshot shows the
     * `$__c_va` entry.
     *
     * @param string   $name    The name of the variable to register.
     * @param int|null $tplLine Line of the directive that requested the
     *                          registration, when known.  It is only used to
     *                          point the error at the offending directive
     *                          rather than at a bare variable name.
     */
    public function registerVar(string $name, ?int $tplLine = null)
    {
        // Accept `name` (what the tokenizer passes) as well as `$name`, the
        // spelling a directive author is more likely to use.  Exactly ONE sigil
        // is stripped: `$$x` is not a variable name, and stripping both would
        // silently register `x` — a name the caller never asked for.
        if ($name !== '' && $name[0] === '$') {
            if (($name[1] ?? '') === '$') {
                $this->rejectVar("Invalid variable name: '{$name}'", $tplLine);
            }
            $raw  = $name;
            $name = \substr($name, 1);
        } else {
            $raw = $name;
        }

        $this->assertBindableName($name, $raw, $tplLine);

        $this->localVars[$name]       = '$' . $name;
        $this->dynamicBindings[$name] = true;
        $this->tokenizer->setLocalVars($this->localVars);
        $this->tokenizer->setDynamicBindings($this->dynamicBindings);
    }

    private function rejectVar(string $message, ?int $tplLine): void
    {
        [$file, $line] = $this->resolveCurrentLocation($tplLine);
        throw new ClarityException($message, $file, $line);
    }

    /**
     * Unregister a local variable from the compile-time context.
     *
     * @param string $name  The name of the variable to unregister.
     */
    public function unregisterVar(string $name)
    {
        unset($this->localVars[$name], $this->dynamicBindings[$name]);
        $this->tokenizer->setLocalVars($this->localVars);
        $this->tokenizer->setDynamicBindings($this->dynamicBindings);
    }

    /**
     * Get the currently registered local variables.
     *
     * @return array<string, string> Map of local variable names to their PHP representations.
     */
    public function getVars(): array
    {
        return $this->localVars;
    }

    /**
     * Directive keywords a macro may not be named after.
     *
     * `{% call name() %}` puts the macro name in the keyword namespace, so a name
     * that is itself a tag keyword would make `{% call if(…) %}` ambiguous, and
     * {@see BodyCompilerTrait::compileBlock()} dispatches on the first keyword and
     * never reaches `call`. The registry is checked for its own keywords
     * (`hasDirective()`) rather than mirrored here, so a module-added directive
     * cannot be shadowed. This list covers only the built-in keywords.
     *
     * `extends`, `block` and `endblock` are included even though they are consumed
     * before that dispatch. A macro body is spliced inside a layout's structure
     * and cannot provide one, so naming a macro after them would promise something
     * the engine cannot deliver.
     */
    private const RESERVED_MACRO_NAMES = [
        'if', 'elseif', 'else', 'endif',
        'for', 'endfor',
        'set', 'extends', 'block', 'endblock',
        'include', 'php', 'call', 'parent',
        // `caller` is the slot directive. A macro of that name would be shadowed by
        // the builtin inside any `{% call %}…{% endcall %}`, which is worse than
        // refusing the name outright.
        'caller',
    ];

    // -------------------------------------------------------------------------
    // Macros
    // -------------------------------------------------------------------------

    /**
     * Scan $source for `{% macro NAME(params) %}...{% endmacro %}` definitions,
     * store them in $this->macros, and strip the definitions from the source.
     *
     * Structure comes from the tag list, so a `{% macro %}` inside a comment is
     * not a definition and a `{% endmacro %}` inside a string cannot close one.
     * A macro body is spliced inline at each call site
     * ({@see compileMacroCall()}), so it is never compiled where it is written;
     * holding the body aside as text and leaving nothing behind is what makes the
     * definition cost nothing at the point it is declared.
     *
     * @param string $source       Merged template source (mutated in place).
     * @param string $templateName Logical name, for the location of a bad definition.
     */
    private function extractMacros(string &$source, string $templateName = ''): void
    {
        if (!\str_contains($source, 'macro')) {
            return;
        }

        // `extractMacros()` already guards on `macro`; this is the pass that
        // needs no guard because it is only reached when the word exists.
        $map  = $this->tagMap($source);
        $tags = $map->blocks(['macro', 'endmacro']);
        if ($tags === []) {
            return;
        }

        $body      = '';
        $pos       = 0;
        $after     = 0;
        $trimTail  = false;
        $open      = null;

        foreach ($tags as $tag) {
            if ($tag->is('endmacro')) {
                if ($open === null) {
                    throw new ClarityException(
                        "'{% endmacro %}' without a matching '{% macro %}'.",
                        $templateName,
                        $tag->line
                    );
                }

                $macroBody = \substr($source, $open['end'], $tag->start - $open['end']);

                // A macro body is spliced at its CALL SITE, so any `{% call %}…
                // {% endcall %}` inside it belongs to that site, not to this one.
                // Capture its slots here, against the body alone: the top-level
                // pass never sees this text after extractMacros() removes it, and
                // capturing against the whole template source (before this
                // removal) would bind the inner call to the WRONG slot.
                $this->extractCallerBodies($macroBody, $templateName);

                $this->registerMacro(
                    $open['name'],
                    $open['params'],
                    $macroBody,
                    $templateName,
                    $source,
                    $open['start']
                );

                $open     = null;
                $pos      = $tag->end;
                $after    = $tag->end;
                $trimTail = self::hasTrimMarker($source, $tag, 'before-closer');
                continue;
            }

            if ($open !== null) {
                $nestedName = $this->parseMacroTag($tag, $templateName)['name'];

                throw new ClarityException(
                    "Nested macro definitions are not supported: define '{$nestedName}' at the "
                        . 'top level, or in an included macro library.',
                    $templateName,
                    $tag->line
                );
            }

            $parsed = $this->parseMacroTag($tag, $templateName);

            $chunk = \substr($source, $pos, $tag->start - $pos);
            if (self::hasTrimMarker($source, $tag, 'after-opener')) {
                $chunk = \rtrim($chunk, " \t\r\n");
            }
            $body .= $trimTail ? \ltrim($chunk, " \t\r\n") : $chunk;

            $open = [
                'start'  => $tag->start,
                'end'    => $tag->end,
                'name'   => $parsed['name'],
                'params' => $this->parseMacroParams($parsed['params'], $templateName, $source, $tag->start),
            ];
            $pos = $tag->end;
        }

        if ($open !== null) {
            throw new ClarityException(
                "Unclosed '{% macro %}' tag: add '{% endmacro %}'.",
                $templateName,
                $this->sourceLineAtOffset($source, $open['start'])
            );
        }

        if ($after === 0) {
            return;
        }

        $tail   = \substr($source, $after);
        $source = $body . ($trimTail
            ? \ltrim($tail, " \t\r\n")
            : self::stripOneLineBreakAfterTag($tail));
    }

    /**
     * Whether a tag carries a whitespace-control `-` on the requested side.
     *
     * `after-opener` is the `-` of `{%-`, `before-closer` the `-` of `-%}`.
     */
    private static function hasTrimMarker(string $source, Tag $tag, string $side): bool
    {
        return $side === 'after-opener'
            ? ($source[$tag->start + 2] ?? '') === '-'
            : ($source[$tag->end - 3] ?? '') === '-';
    }

    /**
     * Parse a `{% macro … %}` tag's content into a name and a raw parameter list.
     *
     * Refuses the removed `@`-prefixed spelling and a nameless tag here, so the
     * message names the mistake instead of surfacing as a PHP error later.
     *
     * @return array{name: string, params: string}
     *
     * @throws ClarityException
     */
    private function parseMacroTag(Tag $tag, string $templateName): array
    {
        $rest = $tag->rest();

        if ($rest !== '' && $rest[0] === '@') {
            throw new ClarityException(
                "Macro definitions are spelled '{% macro name(params) %}': drop the '@'.",
                $templateName,
                $tag->line
            );
        }

        if (\preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*(?:\((.*)\))?\s*$/s', $rest, $m) !== 1) {
            throw new ClarityException(
                "Empty '{% macro %}' tag: it needs a name, as in '{% macro card(title) %}'.",
                $templateName,
                $tag->line
            );
        }

        return ['name' => $m[1], 'params' => $m[2] ?? ''];
    }

    /**
     * Validate one `{% macro %}` definition and record it.
     *
     * @param list<array{name: string, default: ?string}> $params
     */
    private function registerMacro(
        string $name,
        array $params,
        string $body,
        string $templateName,
        string $source,
        int $tagStart
    ): void {
        foreach ($params as $param) {
            $this->validateLocalName($param['name'], 'macro parameter', $templateName, $source, $tagStart);
        }
        if (\in_array($name, self::RESERVED_MACRO_NAMES, true)) {
            throw new ClarityException(
                "Macro name '{$name}' is a directive keyword. Choose another name.",
                $templateName,
                $this->sourceLineAtOffset($source, $tagStart)
            );
        }

        $this->macros[$name] = ['params' => $params, 'body' => $body];
    }

    /**
     * Parse a `{% macro %}` parameter list into names and optional defaults.
     *
     * A parameter is `name`, or `name = <expression>`. The default is held as
     * TEXT and compiled at each CALL SITE, exactly as an argument is: a macro is
     * spliced inline, so the definition has no scope of its own, and a default
     * reads the caller's variables plus the parameters bound before it.
     *
     * Optional parameters must come last, because a call binds positionally: a
     * defaulted parameter followed by a required one could never be omitted, so
     * the required one would always have to be passed as well.
     *
     * @param string $raw      Text between the definition's parentheses.
     * @param int    $tagStart Offset of the definition tag, for the error line.
     * @return list<array{name: string, default: ?string}>
     */
    private function parseMacroParams(string $raw, string $templateName, string $source, int $tagStart): array
    {
        if (\trim($raw) === '') {
            return [];
        }

        $params = [];

        foreach ($this->splitArgList($raw) as $piece) {
            $piece = \trim($piece);
            if ($piece === '') {
                continue;
            }

            $eq      = $this->findDefaultSeparator($piece);
            $name    = \trim($eq === null ? $piece : \substr($piece, 0, $eq));
            $default = $eq === null ? null : \trim(\substr($piece, $eq + 1));

            if (!Tokenizer::isIdentifier($name)) {
                throw new ClarityException(
                    "Invalid macro parameter '{$piece}': a parameter is 'name' or 'name = <expression>'.",
                    $templateName,
                    $this->sourceLineAtOffset($source, $tagStart)
                );
            }

            if ($default === '') {
                throw new ClarityException(
                    "Macro parameter '{$name}' has no default value: write '{$name} = <expression>', "
                        . "or drop the '=' to make it required.",
                    $templateName,
                    $this->sourceLineAtOffset($source, $tagStart)
                );
            }

            if ($default === null && $params !== [] && \end($params)['default'] !== null) {
                throw new ClarityException(
                    "Required macro parameter '{$name}' follows an optional one: optional parameters "
                        . 'must come last, so either give it a default too or move it before them.',
                    $templateName,
                    $this->sourceLineAtOffset($source, $tagStart)
                );
            }

            $params[] = ['name' => $name, 'default' => $default];
        }

        return $params;
    }

    /**
     * Offset of the `=` that separates a parameter's name from its default, or
     * null when the parameter has no default.
     *
     * The comparison operators are what this has to step over: `a == 1`, `a != 1`,
     * `a >= 1`, `a <= 1` and `a => 1` all contain `=` yet none of them introduces
     * a default. A parameter name is a bare identifier, so the FIRST `=` that is
     * not part of one of those is the separator.
     */
    private function findDefaultSeparator(string $piece): ?int
    {
        $len      = \strlen($piece);
        $depth    = 0;
        $inSingle = false;
        $inDouble = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $piece[$i];

            if (($inSingle || $inDouble) && $ch === '\\' && $i + 1 < $len) {
                $i++;
                continue;
            }
            if ($ch === "'" && !$inDouble) {
                $inSingle = !$inSingle;
                continue;
            }
            if ($ch === '"' && !$inSingle) {
                $inDouble = !$inDouble;
                continue;
            }
            if ($inSingle || $inDouble) {
                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
            } elseif ($ch === '=' && $depth === 0) {
                $prev = $i > 0 ? $piece[$i - 1] : '';
                $next = $i + 1 < $len ? $piece[$i + 1] : '';

                // `==`, `=>`, `!=`, `>=`, `<=` — never a default separator.
                if ($next === '=' || $next === '>' || \str_contains('!=<>', $prev)) {
                    continue;
                }

                return $i;
            }
        }

        return null;
    }

    /**
     * Reject a name a template binds as a PHP LOCAL of its own, where the name
     * is one the render frame already uses for something else.
     *
     * A macro parameter is the one binding site that spells a plain PHP local
     * directly (`$p = …`) instead of going through {@see assertBindableName()},
     * so the reserved-prefix rule has to be repeated here.  Without it a macro
     * parameter could claim `__c_fn`, and in sandbox mode — where a filter use
     * forces `$__c_fn = $this->functions;` to be unpacked — the body could then
     * read the callable registry through it.
     *
     * @param int $offsetIn Where to measure the reported line from, when the
     *                      binding tag is not the text `$name` appears in.
     */
    private function validateLocalName(
        string $name,
        string $what,
        string $templateName,
        string $source,
        int $offsetIn = -1
    ): void {
        // The reservation is collision avoidance and, for `__c_fn`/`__c_sv`,
        // reachability: those two are the registries a sandboxed template must
        // never name.  `assertBindableName()` enforces the same rule for every
        // other binder, so the wording is shared rather than duplicated.
        if (\str_starts_with($name, self::INTERNAL_PREFIX)) {
            throw new ClarityException(
                "Invalid {$what} name '{$name}': names starting with '"
                    . self::INTERNAL_PREFIX . "' are reserved for internal use.",
                $templateName,
                $offsetIn < 0 ? 0 : $this->sourceLineAtOffset($source, $offsetIn)
            );
        }

        if (!\in_array($name, self::RESERVED_NAMES, true)) {
            return;
        }

        throw new ClarityException(
            "Invalid {$what} name '{$name}': PHP cannot bind it.",
            $templateName,
            $offsetIn < 0 ? 0 : $this->sourceLineAtOffset($source, $offsetIn)
        );
    }

    /**
     * Extract `{% php <code> %}` regions from the source, replacing each with a
     * line-preserving sentinel tag that {@see compileSourceInto()} later turns
     * back into raw PHP.
     *
     * One spelling is accepted:
     *
     *   {% php <code> %}
     *
     * It carries one statement -- or one fragment of a control structure -- per
     * tag, which is what lets PHP structure wrap template markup without a single
     * tag spanning it:
     *
     *   {% php if ($items) : %}
     *   ... markup ...
     *   {% php endif %}
     *
     * The body may also span lines: the `.` below is `/s`, so
     *
     *   {% php
     *   $a = 1;
     *   echo $a;
     *   %}
     *
     * is a multi-statement tag.  It is an OPEN-MODE feature and is rejected while
     * the sandbox is enabled.
     *
     * The body is held aside rather than tokenized, for two reasons:
     *  - It must reach the compiled class VERBATIM: only the surrounding `{% %}`
     *    trivia is stripped, the body's own whitespace is kept.
     *  - Its interior may be text the template tokenizer would mis-scan (an
     *    unbalanced `{`, a `?>` tag, a template fragment), so the sentinel keeps
     *    only the region's LINE COUNT, which preserves the mapping of every
     *    following segment.
     *
     * LIMITATION: none any more. The body used to be found with a non-greedy
     * regex, so a literal `%}` inside a PHP string ended the region early. The
     * tag list comes from the scanner, which is quote-aware, so
     * `{% php echo "100%}"; %}` now carries the whole statement.
     *
     * @param string $source Merged template source (mutated in place).
     */
    private function extractPhpBlocks(string &$source): void
    {
        // Two cheap guards: no tag at all, or no `php` word at all. Most templates
        // have neither, and this is what keeps them off the scan path entirely.
        if (!self::mentions($source, '{%') || !self::mentions($source, 'php')) {
            return;
        }

        $map  = $this->tagMap($source);
        $tags = $map->allOf('php');

        if ($tags === []) {
            return;
        }

        // Deny BEFORE storing a body: the scan replaces each tag with a sentinel,
        // so a check inside it can no longer see where the tag was. Asking here
        // keeps the tag's own line, and makes this the single gate --
        // storePhpBlock() is unreachable while the rule is denied.
        //
        // An empty `{% php %}` is not a raw-PHP region and keeps its own message,
        // raised by the code generator, which still sees the tag.
        $replacements = [];
        foreach ($tags as $tag) {
            $body = $tag->rest();

            if (\trim($body) === '') {
                continue;
            }

            $raw = \substr($source, $tag->start, $tag->end - $tag->start);

            if (!$this->policy->allows('rawPhp')) {
                throw new ClarityException(
                    "'{% php %}' is not allowed by this policy. "
                        . "Grant the 'rawPhp' rule to allow it.",
                    $this->resolveOffsetLocation($source, $tag->start)[0],
                    $tag->line,
                    $this->templatePath($this->resolveOffsetLocation($source, $tag->start)[0])
                );
            }

            // The body's line offset is the number of line breaks the OPENER
            // spans: `{% php` followed by a newline means the body starts one
            // line below the tag. Getting this wrong shifts every reported line
            // in a multi-line body by that amount.
            $openerBreaks = \preg_match('/^\{%-?\s*php\s+/i', $raw, $m) === 1
                ? \substr_count($m[0], "\n")
                : 0;

            $replacements[] = [
                $tag->start,
                $tag->end,
                $this->storePhpBlock($raw, ' ' . $body, $openerBreaks),
            ];
        }

        // Splice from the end so earlier offsets stay valid. The sentinel is
        // emitted in place of the tag, so surrounding text is untouched.
        foreach (\array_reverse($replacements) as [$start, $end, $sentinel]) {
            $source = \substr($source, 0, $start) . $sentinel . \substr($source, $end);
        }
    }

    /**
     * Locate a compile construct from its byte offset in the source currently
     * being compiled, as a [file, line] pair for a {@see ClarityException}.
     *
     * The compiler's normal mapping (the `$mappedSourcePath` cursor) is driven by
     * the SEGMENT scan: it advances as segments are compiled, so it cannot answer
     * for a pre-scan construct, and it cannot see that an inlined include started
     * mid-file.  Both are answered here instead:
     *
     *  - `{# @source … #}` markers, which inheritance and includes already emit,
     *    are the file identity for every region of the merged source, so the
     *    innermost marker before the offset names the file;
     *  - inlining an include copies its markers into the host's source, so the
     *    line is resolved relative to that marker and is correct for both an
     *    included file and a plain one.
     *
     * @param string $source Merged source being compiled.
     * @param int    $offset Byte offset of the construct inside $source.
     * @return array{0:string, 1:int} Logical template name and 1-based line.
     */
    private function resolveOffsetLocation(string $source, int $offset): array
    {
        $sourceName = $this->compileStack === [] ? '' : \end($this->compileStack);

        // A macro body is compiled as its own unit and carries no `{# @source #}`
        // marker of its own, so the markers (or the unit name) would otherwise be
        // returned with the internal `#macro#` suffix — the same reason
        // {@see resolveCurrentLocation()} strips it.
        $macroAt = \strpos($sourceName, '#macro#');
        if ($macroAt !== false) {
            return [\substr($sourceName, 0, $macroAt), $this->sourceLineAtOffset($source, $offset)];
        }

        // No `resolveSegmentSource()` here: that cursor tracks the SEGMENT scan of
        // the source being inlined INTO.  An include's own pre-scan happens while
        // that cursor still names the host, so applying it would report the host
        // file for an error in the included one.  The markers are already the
        // authoritative unit identity.
        return $this->resolveSourceOriginAtOffset($source, $sourceName, $offset);
    }

    /**
     * The physical path the active loader reported for a logical template name,
     * or '' when it reported none.
     *
     * Paths travel with the source ({@see TemplateSource::$path}) and are recorded
     * by {@see readWithDep()}, so this is a lookup rather than a re-derivation.
     *
     * @param string $templateName Logical name, or a `<name>#macro#<macro>` unit.
     */
    private function templatePath(string $templateName): string
    {
        return $this->resolvedPaths[self::baseTemplateName($templateName)] ?? '';
    }

    /**
     * Strip the internal `#macro#…` suffix a macro body carries as its unit name.
     */
    private static function baseTemplateName(string $unitName): string
    {
        $macroAt = \strpos($unitName, '#macro#');

        return $macroAt === false ? $unitName : \substr($unitName, 0, $macroAt);
    }

    /**
     * Register one raw-PHP body and return the sentinel tag that replaces it.
     *
     * The `rawPhp` rule was already checked by {@see extractPhpBlocks()},
     * which is the only caller: it has to refuse before the sentinel exists, or
     * the offending tag has no position left to report.
     *
     * @param string $rawTag  The whole tag as written, delimiters included.
     * @param string $bodyRaw Body exactly as written, before the closing `%}`.
     * @param int    $offset  Line breaks the OPENING portion spans — the line
     *                        distance from the tag to its body's first line.
     *                        Callers compute it; see {@see extractPhpBlocks()}.
     */
    private function storePhpBlock(string $rawTag, string $bodyRaw, int $offset): string
    {
        $body = \rtrim($bodyRaw);

        // Give a complete statement its terminator, but never a fragment that
        // ends INSIDE a control structure: `if ($x) :`, `else:`, `{` and `}` are
        // decided by the author's last character (`endif` still needs its `;`).
        // Appending after `:` or `{` would be legal but would also mangle the
        // text a reader sees in the compiled class.
        if ($body !== '' && !\str_contains(';}{:', $body[-1])) {
            $body .= ';';
        }

        $token = '@@CLARITY_PHP_' . (++$this->phpBlockSeq) . '@@';
        $this->phpBlockBodies[$token] = ['body' => $body, 'offset' => $offset];

        // Keep it a BLOCK tag so the tokenizer routes it to the block arm. The
        // newlines go INSIDE the tag (not after it): that preserves every
        // following segment's original line number for the source map without
        // turning the padding into output text.
        //
        // Counted from the WHOLE original tag, because that is what the following
        // segments need in order to keep their own line numbers.
        return '{%' . $token . \str_repeat("\n", \substr_count($rawTag, "\n")) . '%}';
    }

    /**
     * Compile `{% call name(args) %}`: the tag form of a macro call.
     *
     * `call` is dispatched here rather than through the registry, so a call is
     * never routed to a registered directive of the same name. The parse is
     * deliberately loose about the closing parenthesis — {@see splitArgList()}
     * understands nesting and quotes, so a trailing `)` is the only thing that
     * can actually be wrong, and the hint handles that case.
     */
    /**
     * Compile `{% call name(args) %}`, optionally with a caller body.
     *
     * With a body the whole construct was replaced by a single `call_slot` tag (see
     * `extractCallerBodies()`), so this path only ever handles a body-less call.
     */
    private function compileMacroCallTag(
        string $rest,
        string $sourcePath,
        int $tplLine,
        array &$lines
    ): string {
        if (!\preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\s*\((.*)\)\s*$/s', \trim($rest), $m)) {
            throw new ClarityException(
                "Invalid macro call syntax: '{$rest}'. Write {% call name(args) %}.",
                $sourcePath,
                $tplLine,
                $this->templatePath($sourcePath)
            );
        }

        $this->compileMacroCall($m[1], $m[2], $sourcePath, $tplLine, $lines);

        return '';
    }

    /**
     * Explain a bare `{% name(args) %}` that names a macro, suggesting `call`.
     *
     * Without this the tag dies as "Unknown directive 'card'", which sends the
     * author looking for a directive that was never meant to exist. Returns null
     * when the tag names no macro, so the caller keeps the ordinary error.
     *
     * The name is read from the raw tag, not from the lowercased keyword: a macro
     * name is an identifier, so `Card` and `card` are different macros.
     *
     * A tag whose name is glued to its parenthesis (`{% card(x) %}`) has no
     * separating space, so `$content` is used rather than the keyword the caller
     * split off — which for such a tag is the whole call.
     */
    private function macroCallSyntaxHint(string $content): ?string
    {
        if (!\preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $content, $m) || !isset($this->macros[$m[1]])) {
            return null;
        }

        return "Unknown directive '{$m[1]}'. Did you mean {% call {$content} %}?";
    }

    /**
     * Explain a `{% macro … %}` tag that reached directive dispatch: either a
     * definition with no `{% endmacro %}`, or the removed `@`-prefixed spelling.
     * The pre-scan handles the well-formed case, so neither shape can be parsed
     * here; this only has to say which mistake it was.
     */
    private function macroDefinitionError(string $content): string
    {
        return \str_contains($content, '@')
            ? "Macro definitions are spelled '{% macro name(params) %}': drop the '@'."
            : "Unclosed '{% macro %}' tag: add '{% endmacro %}'.";
    }

    /**
     * Replace each `{% call … %}…{% endcall %}` block with a single composite tag.
     *
     * The caller body is a SLOT: it is compiled only where the macro writes
     * `{% caller %}`, possibly zero or many times, so compiling it where it was
     * written would be wrong.
     *
     * The whole span is replaced — opener, body and closer — by one tag carrying
     * the call's arguments and the captured body. Doing it as one unit is what makes
     * the ordering work: a separate `{% call %}` tag would have to expand the macro
     * before the body's position was reached, and would have nothing to push.
     *
     * The replacement is the same width as the original, with newlines preserved, so
     * every following line number survives.
     *
     * Called from the top-level pre-scan AND from `registerMacro()` for each macro
     * body, because a macro body is spliced at its call site: a `{% call %}` written
     * inside a definition belongs to that site, so capturing it against the whole
     * template source would bind it to the wrong slot.
     *
     * @param string $source Merged template source (mutated in place).
     */
    private function extractCallerBodies(string &$source, string $templateName = ''): void
    {
        if (!self::mentions($source, 'call')) {
            return;
        }

        $map   = $this->tagMap($source);
        $calls = $map->pairs('call', 'endcall', false);

        // A `{% call %}` with no `{% endcall %}` is NOT an error: that is the plain
        // macro-call form. Only a paired call is a slot, which is exactly what
        // `pairs()` returns. (A macro that writes `{% caller %}` while invoked
        // without a body reports that at the `{% caller %}` itself.)
        if ($calls === []) {
            return;
        }

        // Sort by start offset so the rebuild below is a single forward pass over
        // the ORIGINAL string. Nested spans are naturally inside their parent, and
        // because nothing is spliced in place, offsets never shift.
        \usort(
            $calls,
            static fn(array $a, array $b): int => $a[2]->start <=> $b[2]->start
        );

        $out     = '';
        $cursor  = 0;

        foreach ($calls as [ , , $open, $close]) {
            // A nested call lies inside its parent's span; the parent's capture
            // already includes it, and the parent body is re-scanned when it is
            // compiled. Skipping it here keeps the outer replacement whole.
            if ($open->start < $cursor) {
                continue;
            }

            $token = '@@CLARITY_SLOT_' . (++$this->slotSeq) . '@@';

            $this->callerSlots[$token] = [
                'call' => $open->rest(),
                'body' => $map->between($open, $close),
                // A slot body gets its own unit identity. It is nested INSIDE the
                // enclosing template's unit while it is compiled, and the
                // compile-stack recursion guard would otherwise see the host name
                // twice and report a phantom recursive include.
                'file' => $templateName . '#slot#' . $token,
                'line' => $open->line,
            ];

            // Keep the line count of the replaced span, so every following line
            // number still matches the author's file.
            $spanned = \substr_count(\substr($source, $open->start, $close->end - $open->start), "\n");

            $out .= \substr($source, $cursor, $open->start - $cursor)
                . '{% call_slot ' . $token . ' %}'
                . \str_repeat("\n", $spanned);

            $cursor = $close->end;
        }

        $source = $out . \substr($source, $cursor);
    }

    /**
     * Inline a macro call into the current output. Params become
     * PHP locals ($__c_m_paramName) scoped to the macro body.
     *
     * An argument is positional or named — `{% call card("Hi", language: "bash") %}`.
     * Positional arguments bind to the parameters in declaration order; a named
     * argument binds to the parameter of that name, which is what lets a call
     * skip a middle optional parameter without having to spell out the ones
     * before it. Mixing the two is allowed as long as no parameter is bound
     * twice and a positional argument never follows a named one (the rule the
     * tokenizer already applies to filter and function calls).
     */
    private function compileMacroCall(
        string $name,
        string $argsRaw,
        string $sourcePath,
        int $tplLine,
        array &$lines
    ): void {
        $this->assertNestingAllowed($sourcePath, $tplLine);

        if (!isset($this->macros[$name])) {
            throw new ClarityException("Call to undefined macro '{$name}'", $sourcePath, $tplLine);
        }

        // Cycle detection: if this macro is already on the expansion stack, we have a cycle.
        if (\in_array($name, $this->macroExpansionStack, true)) {
            $cycle = [...$this->macroExpansionStack, $name];
            throw new ClarityException(
                'Macro cycle detected: ' . \implode(' → ', $cycle),
                $sourcePath,
                $tplLine
            );
        }

        $macro  = $this->macros[$name];
        $params = $macro['params'];

        // Split into named/positional pieces; the tokenizer owns the grammar, so
        // the duplicate / positional-after-named / empty-argument rules are not
        // re-implemented here.
        [$args, $named] = $this->withLocation(
            function () use ($argsRaw) {
                $positional = [];
                $named      = [];
                foreach ($this->tokenizer->splitArgumentList($argsRaw) as $piece) {
                    if ($piece['name'] === null) {
                        $positional[] = $piece['expr'];
                    } else {
                        $named[$piece['name']] = $piece['expr'];
                    }
                }
                return [$positional, $named];
            },
            $sourcePath,
            $tplLine
        );

        // Reject a name that is not a parameter: a typo would otherwise be
        // silently dropped and the parameter would fall back to its default.
        foreach ($named as $given => $_) {
            foreach ($params as $param) {
                if ($param['name'] === $given) {
                    continue 2;
                }
            }
            throw new ClarityException(
                "Macro '{$name}' has no parameter '{$given}'.",
                $sourcePath,
                $tplLine
            );
        }

        // A call may omit trailing parameters that carry a default. Too many
        // positional arguments, or a required parameter that neither a
        // positional nor a named argument fills, is an error.
        $positional = [];
        foreach ($args as $arg) {
            if (\trim($arg) !== '') {
                $positional[] = $arg;
            }
        }

        if (\count($positional) > \count($params)) {
            throw new ClarityException(
                "Macro '{$name}' expects " . \count($params) . ' argument(s), got '
                    . (\count($positional) + \count($named)),
                $sourcePath,
                $tplLine
            );
        }

        $missingRequired = [];
        foreach ($params as $idx => $param) {
            if ($param['default'] !== null) {
                continue;
            }
            if (!isset($positional[$idx]) && !isset($named[$param['name']])) {
                $missingRequired[] = $param['name'];
            }
        }

        if ($missingRequired !== []) {
            if ($named === []) {
                // Positional-only call: keep the long-standing arity message.
                throw new ClarityException(
                    "Macro '{$name}' expects " . \count($params) . ' argument(s), got '
                        . \count($positional),
                    $sourcePath,
                    $tplLine
                );
            }
            throw new ClarityException(
                "Macro '{$name}' is missing required parameter(s): " . \implode(', ', $missingRequired) . '.',
                $sourcePath,
                $tplLine
            );
        }

        // Bind in DECLARATION order, so a default compiled later sees the
        // parameters already bound before it (`b = a ~ "!"`), whichever way the
        // call happened to supply them.
        $bindings = [];
        foreach ($params as $idx => $param) {
            $paramName  = $param['name'];
            $given      = isset($positional[$idx]) ? \trim($positional[$idx]) : '';
            $byName     = $named[$paramName] ?? null;

            if ($given !== '' && $byName !== null) {
                throw new ClarityException(
                    "Macro '{$name}': parameter '{$paramName}' is passed both positionally and by name.",
                    $sourcePath,
                    $tplLine
                );
            }

            if ($given !== '') {
                $bindings[$paramName] = ['expr' => $given, 'default' => false];
            } elseif ($byName !== null) {
                $bindings[$paramName] = ['expr' => $byName, 'default' => false];
            } elseif ($param['default'] !== null) {
                $bindings[$paramName] = ['expr' => $param['default'], 'default' => true];
            } else {
                throw new ClarityException(
                    "Macro '{$name}': argument " . ($idx + 1) . " for parameter '{$paramName}' is missing "
                        . 'and it has no default value.',
                    $sourcePath,
                    $tplLine
                );
            }
        }

        // Assign each argument to a unique PHP local; save compile-scope for restore.
        //
        // Two scopes are in play while binding. An ARGUMENT is an expression the
        // caller wrote, so it compiles in the caller's scope — the parameter it
        // is being bound to must not shadow a variable of the same name in it.
        // A DEFAULT belongs to the definition, so it compiles with the parameters
        // already bound, which lets `b = a ~ "!"` read `a` (as Jinja does).
        $callerVars = $this->localVars;
        $callerDyn  = $this->dynamicBindings;
        $boundVars  = [];
        $boundDyn   = [];

        $restore = [];
        foreach ($bindings as $paramName => $binding) {
            $phpVar = '$__c_m_' . $paramName;

            if (!$binding['default']) {
                $scopeVars = $callerVars;
                $scopeDyn  = $callerDyn;
            } else {
                $scopeVars = $boundVars + $callerVars;
                $scopeDyn  = $boundDyn + $callerDyn;
            }

            $expression = $binding['expr'];

            $this->tokenizer->setLocalVars($scopeVars);
            $this->tokenizer->setDynamicBindings($scopeDyn);

            $phpExpr = $this->withLocation(
                fn() => $this->tokenizer->processCondition($expression),
                $sourcePath,
                $tplLine
            );
            $this->addPhpLines($lines, $phpVar . ' = ' . $phpExpr . ';', $tplLine, $sourcePath);

            $restore[$paramName] = [
                'var' => $callerVars[$paramName] ?? null,
                'dyn' => isset($callerDyn[$paramName]),
            ];
            $boundVars[$paramName] = $phpVar;
            $boundDyn[$paramName]  = true;
        }

        // The body sees every parameter, shadowing a caller variable of the same
        // name — `+` keeps the LEFT operand's keys.
        $this->localVars       = $boundVars + $callerVars;
        $this->dynamicBindings = $boundDyn + $callerDyn;
        $this->tokenizer->setLocalVars($this->localVars);
        $this->tokenizer->setDynamicBindings($this->dynamicBindings);

        // Push to expansion stack, compile the macro body inline, then pop.
        $this->macroExpansionStack[] = $name;
        try {
            $this->compileSourceInto($macro['body'], $sourcePath . '#macro#' . $name, $lines);
        } finally {
            \array_pop($this->macroExpansionStack);
        }

        // Restore compile-scope.
        foreach ($restore as $param => $old) {
            if ($old['var'] === null) {
                unset($this->localVars[$param]);
            } else {
                $this->localVars[$param] = $old['var'];
            }

            if ($old['dyn']) {
                $this->dynamicBindings[$param] = true;
            } else {
                unset($this->dynamicBindings[$param]);
            }
        }
        $this->tokenizer->setLocalVars($this->localVars);
        $this->tokenizer->setDynamicBindings($this->dynamicBindings);
    }

    /**
     * Split a comma-separated argument list, respecting nested parentheses and quoted strings.
     *
     * @return list<string>
     */
    private function splitArgList(string $input): array
    {
        $parts    = [];
        $depth    = 0;
        $start    = 0;
        $len      = \strlen($input);
        $inSingle = false;
        $inDouble = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $input[$i];
            if (($inSingle || $inDouble) && $ch === '\\' && $i + 1 < $len) {
                $i++;
                continue;
            }
            if ($ch === "'" && !$inDouble) {
                $inSingle = !$inSingle;
                continue;
            }
            if ($ch === '"' && !$inSingle) {
                $inDouble = !$inDouble;
                continue;
            }
            if (!$inSingle && !$inDouble) {
                if ($ch === '(' || $ch === '[') {
                    $depth++;
                } elseif ($ch === ')' || $ch === ']') {
                    $depth--;
                } elseif ($ch === ',' && $depth === 0) {
                    $parts[] = \substr($input, $start, $i - $start);
                    $start = $i + 1;
                }
            }
        }
        $parts[] = \substr($input, $start);
        return $parts;
    }
}

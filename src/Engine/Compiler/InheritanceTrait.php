<?php

namespace Clarity\Engine\Compiler;

use Clarity\ClarityException;

/**
 * Extracted from Clarity\Engine\Compiler to keep each file small. See that class for docs.
 */
trait InheritanceTrait
{

    // -------------------------------------------------------------------------
    // Extends / Block resolution (static, at compile-time)
    // -------------------------------------------------------------------------

    /**
     * If the source contains {% extends "…" %}, load the parent, merge blocks,
     * and return the merged source.  Recursive: parent may itself extend.
     *
     * @param string $source       Full source of the child template.
     * @param string $currentName  Logical name of the child template (for error reporting).
     * @return string Merged source ready for compilation.
     */
    private function resolveExtends(string $source, string $currentName): string
    {
        if (\in_array($currentName, $this->extendsStack, true)) {
            $chain = [...$this->extendsStack, $currentName];
            throw new ClarityException(
                'Recursive template inheritance detected: ' . \implode(' -> ', $chain),
                $currentName
            );
        }

        $this->extendsStack[] = $currentName;

        try {
            // Structure comes from the scanner, so a commented-out or quoted
            // `{% extends %}` is invisible here. That is the whole point: the
            // template stays a standalone template instead of silently becoming
            // a child of a layout nobody asked for.
            //
            // The cheap word test first: most templates never extend anything,
            // and a scan is three orders of magnitude more expensive than a
            // substring search.
            if (!self::mentions($source, 'extends')) {
                return $this->annotateSourceRegion($source, $currentName, 1);
            }

            $map     = $this->tagMap($source);
            $extends = $map->first('extends');

            if ($extends === null) {
                return $this->annotateSourceRegion($source, $currentName, 1);
            }

            $layoutRef = $this->quotedArgument($extends, 'extends', $currentName);

            $layoutName  = $this->resolveLogicalName($layoutRef, $currentName);
            $childSource = $map->withoutTag($extends);

            $layoutSource = $this->readWithDep($layoutName);

            // Recursively resolve the layout's own extends
            $layoutSource = $this->resolveExtends($layoutSource, $layoutName);

            [$layoutPreamble, $layoutBody, $layoutBodyOffset] = $this->splitLeadingSetPreamble($layoutSource);
            [$childPreamble, $childBody, $childBodyOffset] = $this->splitLeadingSetPreamble($childSource, false);

            // Extract child blocks: {% block name %}...{% endblock %}
            $childBlocks = $this->extractBlocks(
                $childBody,
                $currentName,
                $this->sourceLineAtOffset($childSource, $childBodyOffset)
            );

            // Note: content outside a block in a child is DELIBERATELY still
            // ignored (pinned by `testExtendsStillIgnoresRenderedChildContentOutsideBlocks`).
            // Rejecting it would be a behaviour change that was not part of the
            // agreed validation set; it is recorded in the plan as a separate
            // proposal instead.

            // Merge: replace layout's blocks with child definitions while keeping
            // leading set directives available to layout blocks.
            $merged = $layoutPreamble
                . $this->annotateSourceRegion($childPreamble, $currentName, 1)
                . $this->buildResumeMarker($layoutSource, $layoutName, $layoutBodyOffset)
                . $this->mergeBlocks($layoutBody, $childBlocks, $layoutSource, $layoutName, $layoutBodyOffset);

            return $merged;
        } finally {
            \array_pop($this->extendsStack);
        }
    }

    /**
     * Validate block structure for the source currently being compiled.
     *
     * Called once per compilation unit, before the pre-scan starts cutting the
     * source up, so every diagnostic can still point at the author's own line.
     *
     * A block may NOT be nested inside `{% if %}` or `{% for %}`: the merge only
     * understands block nesting, so a block hidden in a conditional is merged as
     * if it were unconditional, while the condition silently stops applying to
     * it.
     *
     * A block INSIDE another block IS allowed, deliberately diverging from Volt
     * ("Embedding blocks into other blocks is not supported"). It is a widely used
     * pattern: a layout wrapping a narrower block in more markup, and
     * `{% block legal_title %}` nested in `{% block title %}` so a page sets the
     * short title and the layout supplies the suffix. The merge handles it —
     * overrides are matched per name at any depth.
     *
     * Duplicate block names are also deliberately NOT an error: a layout may place
     * the same block in two spots on purpose (a `<meta itemprop>` and a `<title>`
     * both filled from `title`).
     */
    private function assertBlockStructure(string $source, string $templateName, int $baseLine = 1): void
    {
        $this->assertNoStrayEndblock($source, $templateName, $baseLine);

        if (!self::mentions($source, 'block')) {
            return;
        }

        $map = $this->tagMap($source);

        foreach ($map->pairs('block', 'endblock') as [$openIdx, , $open]) {
            $this->blockName($open, $templateName);

            $innermost = $this->structuralEnclosing($map, $openIdx);

            if ($innermost === null) {
                continue;
            }

            throw new ClarityException(
                "A '{% block %}' cannot be defined inside '{% {$innermost->keyword()} %}': a block must "
                    . 'be a top-level template element. Move it out of the '
                    . "'{% {$innermost->keyword()} %}' block.",
                $templateName,
                $baseLine + $this->lineOffset($source, $open->start)
            );
        }
    }

    /**
     * Refuse an `{% endblock %}` with no opener of its own.
     *
     * A stray closer is silently dropped by the code generator, so a misplaced
     * `{% endblock %}` would otherwise shift nothing and report nothing.
     */
    private function assertNoStrayEndblock(string $source, string $templateName, int $baseLine = 1): void
    {
        if (!self::mentions($source, 'endblock')) {
            return;
        }

        $depth = 0;
        foreach ($this->tagMap($source)->all() as $tag) {
            if ($tag->is('block')) {
                $depth++;
            } elseif ($tag->is('endblock')) {
                $depth--;

                if ($depth < 0) {
                    throw new ClarityException(
                        "'{% endblock %}' without a matching '{% block %}': there is no block open here.",
                        $templateName,
                        $baseLine + $this->lineOffset($source, $tag->start)
                    );
                }
            }
        }
    }

    /**
     * The innermost `if` / `for` still open at $index, or null.
     *
     * Only these two matter: a block nested in another block is allowed, so a
     * `block` on the stack is not an enclosing construct for this purpose.
     */
    private function structuralEnclosing(TagMap $map, int $index): ?Tag
    {
        $open = [];

        foreach ($map->all() as $i => $tag) {
            if ($i >= $index) {
                break;
            }

            $keyword = $tag->keyword();

            if ($keyword === 'if' || $keyword === 'for') {
                $open[] = $tag;
                continue;
            }

            if ($keyword === 'endif' || $keyword === 'endfor') {
                \array_pop($open);
            }
        }

        return $open === [] ? null : $open[\array_key_last($open)];
    }


    private function lineOffset(string $source, int $offset): int
    {
        return \substr_count(\substr($source, 0, $offset), "\n");
    }

    /**
     * Split a template into a leading preamble and the remaining body.
     *
     * Only leading whitespace, comments and `{% set %}` directives are kept
     * across inheritance. Content outside blocks in a layout is rendered.
     * Content outside blocks in a child template is ignored, because only the
     * child's blocks are extracted.
     *
     * Driven by the tag list rather than by `\G` regexes, so a `{% set %}` inside
     * a comment is not mistaken for a preamble directive and a `%}` inside a
     * string does not end one early.
     *
     * @param bool $preservePadding When true, keep leading whitespace/comments as-is.
     *                              Child templates pass false so ignored content stays ignored.
     * @return array{0: string, 1: string, 2: int} [preamble, body, body offset]
     */
    private function splitLeadingSetPreamble(string $source, bool $preservePadding = true): array
    {
        $length = \strlen($source);
        if ($length === 0) {
            return ['', '', 0];
        }

        // Without tags there is nothing but text, so the preamble is its leading
        // whitespace and everything else is the body. (It must not be "all
        // preamble": a body that is plain markup still has to be compiled.)
        if (!self::mayContainTag($source)) {
            $lead = \strspn($source, " \t\r\n");

            return $preservePadding
                ? [\substr($source, 0, $lead), \substr($source, $lead), $lead]
                : ['', $source, 0];
        }

        // The preamble can only be whitespace, comments and `{% set %}`. If the
        // first thing after the leading whitespace is neither a comment nor a
        // `{%`, or is a `{%` that does not say `set`, then it is whitespace only —
        // and this answer needs no scan at all. That is the common case for a
        // layout whose body opens with markup or a block.
        $lead = \strspn($source, " \t\r\n");
        $next = \substr($source, $lead, 8);

        if (!\str_starts_with($next, '{#') && !self::opensSetTag($next)) {
            return $preservePadding
                ? [\substr($source, 0, $lead), \substr($source, $lead), $lead]
                : ['', $source, 0];
        }

        $map      = $this->tagMap($source);
        $preamble = '';
        $offset   = 0;

        foreach ($map->all() as $tag) {
            // Anything before this tag is a text run. It is part of the preamble
            // only while it is whitespace; real text ends the preamble.
            if ($tag->start > $offset) {
                $gap = \substr($source, $offset, $tag->start - $offset);
                if (\trim($gap) !== '') {
                    break;
                }

                if ($preservePadding) {
                    $preamble .= $gap;
                }
                $offset = $tag->start;
            }

            if ($tag->isComment()) {
                if ($preservePadding) {
                    $preamble .= \substr($source, $tag->start, $tag->end - $tag->start);
                }
                $offset = $tag->end;
                continue;
            }

            if ($tag->is('set')) {
                $preamble .= \substr($source, $tag->start, $tag->end - $tag->start);
                $offset = $tag->end;
                continue;
            }

            break;
        }

        // Trailing whitespace of a source that is all preamble.
        if ($offset < $length && \trim(\substr($source, $offset)) === '') {
            if ($preservePadding) {
                $preamble .= \substr($source, $offset);
            }
            $offset = $length;
        }

        return [$preamble, \substr($source, $offset), $offset];
    }

    /**
     * Extract all {% block name %}...{% endblock %} definitions from source.
     *
     * Pairing comes from the tag list, so nesting is handled by construction and
     * a `{% block %}` inside a comment is not a block at all.
     *
     * @return array<string, array{content: string, file: string, line: int}> block-name → source metadata
     */
    private function extractBlocks(string $source, string $sourceName, int $baseLine = 1): array
    {
        // Nothing to pair unless the word appears; most bodies have no block.
        if (!self::mentions($source, 'block')) {
            return [];
        }

        $blocks = [];
        $map    = $this->tagMap($source);

        foreach ($map->pairs('block', 'endblock') as [, , $open, $close]) {
            $name = $this->blockName($open, $sourceName);

            if (isset($blocks[$name])) {
                // Fan-out (`title` in <meta> and in <title>) is legitimate and
                // keeps the FIRST definition, which is the pre-refactor
                // behaviour. Duplicate names are therefore not an error.
                continue;
            }

            $blocks[$name] = [
                'content' => $map->between($open, $close),
                'file'    => $sourceName,
                'line'    => $baseLine + \substr_count(\substr($source, 0, $open->start), "\n"),
            ];
        }

        return $blocks;
    }

    /**
     * The name of a `{% block x %}` tag, validated.
     *
     * @throws ClarityException when the tag has no usable name
     */
    private function blockName(Tag $block, string $sourceName): string
    {
        $name = $block->rest();

        if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new ClarityException(
                "Invalid block name '{$name}': a block needs an identifier, as in '{% block content %}'.",
                $sourceName,
                $block->line
            );
        }

        return $name;
    }

    /**
     * Replace each {% block name %}...{% endblock %} in $layoutBody with the
     * child's definition for that block (if one exists).
     *
     * Outermost blocks are replaced, and the content of an un-overridden block is
     * recursed into so a deeper block can still be overridden. Pairing comes from
     * the tag list, which is what makes that nesting correct.
     *
     * @param array<string, array{content: string, file: string, line: int}> $childBlocks
     */
    private function mergeBlocks(
        string $layoutBody,
        array $childBlocks,
        string $layoutSource,
        string $layoutName,
        int $layoutBodyOffset,
        ?TagMap $map = null
    ): string {
        // No block tags: the body is passed through unchanged. This is the hot
        // path for a layout with no blocks and for every recursive call that
        // descends into a block's content.
        if (!self::mentions($layoutBody, 'block')) {
            return $layoutBody;
        }

        // The caller may already hold a map covering these bytes (the layout's
        // own scan), in which case the content was scanned as part of it and
        // re-scanning the substring would repeat that work.
        $map ??= $this->tagMap($layoutBody);
        $pairs  = $map->pairs('block', 'endblock');
        $result = '';
        $offset = 0;

        foreach ($pairs as [$openIdx, $closeIdx, $open, $close]) {
            // Nested pairs are handled by the recursion below; only outermost
            // blocks are spliced here.
            if ($this->hasEnclosingBlock($pairs, $openIdx)) {
                continue;
            }

            $blockName = $this->blockName($open, $layoutName);

            // Everything before this block tag is passed through verbatim.
            $result .= \substr($layoutBody, $offset, $open->start - $offset);

            $parentContent = $map->between($open, $close);

            if (isset($childBlocks[$blockName])) {
                // Use the child's override. The override is re-wrapped so a
                // deeper child in a multi-level chain can still override it.
                $expanded = $this->expandParentPlaceholders($childBlocks[$blockName], $parentContent);
                $result  .= '{% block ' . $blockName . ' %}' . $expanded . '{% endblock %}';

                if ($close->end < \strlen($layoutBody)) {
                    $result .= $this->buildResumeMarker(
                        $layoutSource,
                        $layoutName,
                        $layoutBodyOffset + $close->end
                    );
                }
            } else {
                // Not overridden: keep the parent's content, but recurse so a
                // nested block can still be overridden by the child.
                $result .= $this->mergeBlocks(
                    $parentContent,
                    $childBlocks,
                    $layoutSource,
                    $layoutName,
                    $layoutBodyOffset + $open->end,
                    $map->slice($open->end, $close->start, $parentContent)
                );
            }

            $offset = $close->end;
        }

        // Append any trailing content after the last block.
        $result .= \substr($layoutBody, $offset);

        return $result;
    }

    /**
     * TagMap per distinct source string, for this compilation only.
     *
     * The pre-scan asks the same questions about the same text more than once:
     * `resolveExtends()` scans the child, then `splitLeadingSetPreamble()` and
     * `extractPhpBlocks()` scan it again, and an inherited layout is scanned by
     * each of them in turn. Scanning is the expensive part of the pre-scan, so
     * each source is scanned once and the result is reused.
     *
     * Keyed by content hash rather than by identity because the callers pass
     * plain strings, and reset per compilation so a stale map can never outlive
     * the source it describes.
     *
     * @var array<string, TagMap>
     */
    private array $tagMaps = [];

    /**
     * The TagMap for $source, scanning it at most once per compilation.
     *
     * Scanning is the expensive part of the pre-scan (~0.04 ms for a small
     * template in PHP), and the seven passes ask about the same text. Keying by
     * content hash means each distinct source is scanned once.
     */
    private function tagMap(string $source): TagMap
    {
        $key = $this->tagMapKey($source);

        return $this->tagMaps[$key] ??= TagMap::fromSource($source);
    }

    private function tagMapKey(string $source): string
    {
        return \strlen($source) . ':' . \hash('xxh3', $source);
    }

    /**
     * A TagMap is only needed when the source can contain a tag at all.
     *
     * A large static layout body is the common case, and this keeps it from
     * paying for a scan whose answer is already known.
     */
    private static function mayContainTag(string $source): bool
    {
        return \str_contains($source, '{{')
            || \str_contains($source, '{%')
            || \str_contains($source, '{#');
    }

    /**
     * Whether $probe begins a `{% set … %}` opener.
     *
     * $probe is a short prefix, so this only has to recognise the opener, not the
     * whole tag.
     */
    private static function opensSetTag(string $probe): bool
    {
        return \preg_match('/^\{%-?\s*set\b/', $probe) === 1;
    }

    /**
     * Whether $source mentions $needle at all — a pre-filter, not a parse.
     *
     * Every pre-scan pass needs ONE keyword (`extends`, `macro`, `php`, `block`,
     * `parent`) and most templates contain none of them, yet the pass used to
     * tokenize the whole source before finding that out. A `str_contains()` is
     * roughly three orders of magnitude cheaper than a scan, so asking first is
     * what keeps a plain `{% if %}` template from paying for the pre-scan.
     *
     * A false positive (the word in prose) only costs the scan that would have
     * happened anyway, never correctness.
     */
    private static function mentions(string $source, string $needle): bool
    {
        return \str_contains($source, $needle);
    }

    /**
     * Whether the pair at $openIdx sits inside another pair.
     *
     * @param list<array{0: int, 1: int, 2: Tag, 3: Tag}> $pairs
     */
    private function hasEnclosingBlock(array $pairs, int $openIdx): bool
    {
        foreach ($pairs as [$outerOpen, $outerClose]) {
            if ($outerOpen < $openIdx && $openIdx < $outerClose) {
                return true;
            }
        }

        return false;
    }

    /**
     * The single quoted string argument of a tag, e.g. `{% extends "layout" %}`.
     *
     * Inheritance needs a literal path, not an expression: the layout must be
     * known while the child is being compiled. An unquoted argument is a template
     * error rather than a silently empty layout.
     *
     * @throws ClarityException
     */
    private function quotedArgument(Tag $tag, string $keyword, string $currentName): string
    {
        $raw = $tag->rest();

        if (\preg_match('/^(["\'])(.*)\1$/s', $raw, $m) !== 1 || $m[2] === '') {
            throw new ClarityException(
                "The '{$keyword}' tag needs a quoted template name, as in "
                    . "'{% {$keyword} \"layout\" %}'. Got: '{$raw}'.",
                $currentName,
                $tag->line
            );
        }

        return $m[2];
    }

    /**
     * Resolve `{% parent %}` placeholders inside a child block override.
     *
     * Only a REAL `parent` tag is substituted. Before this used the tag list, the
     * substitution was textual: `{% parent %}` inside a comment or inside an
     * output string literal was replaced too, and because the parent fragment
     * carries a `{# @source #}` marker, that marker ended up inside the author's
     * string — and from there in the rendered HTML.
     *
     * Child and parent fragments are emitted with their own source markers so
     * mapped compile errors keep pointing at the correct template and line.
     *
     * @param array{content: string, file: string, line: int} $childBlock
     */
    private function expandParentPlaceholders(array $childBlock, string $parentContent): string
    {
        $childContent = $childBlock['content'];

        // Most overrides never mention the parent; skip the scan entirely.
        if (!self::mentions($childContent, 'parent')) {
            return $this->annotateSourceRegion($childContent, $childBlock['file'], $childBlock['line']);
        }

        $map          = $this->tagMap($childContent);
        $parents      = $map->allOf('parent');

        if ($parents === []) {
            return $this->annotateSourceRegion($childContent, $childBlock['file'], $childBlock['line']);
        }

        $result = '';
        $offset = 0;

        foreach ($parents as $parentTag) {
            $result .= $this->annotateSourceSlice(
                $childContent,
                $childBlock['file'],
                $childBlock['line'],
                $offset,
                $parentTag->start
            );
            $result .= $parentContent;
            $offset  = $parentTag->end;
        }

        $result .= $this->annotateSourceSlice(
            $childContent,
            $childBlock['file'],
            $childBlock['line'],
            $offset,
            \strlen($childContent)
        );

        return $result;
    }

    private function annotateSourceSlice(
        string $source,
        string $sourceName,
        int $baseLine,
        int $startOffset,
        int $endOffset
    ): string {
        if ($endOffset <= $startOffset) {
            return '';
        }

        return $this->annotateSourceRegion(
            \substr($source, $startOffset, $endOffset - $startOffset),
            $sourceName,
            $baseLine + \substr_count(\substr($source, 0, $startOffset), "\n")
        );
    }
}

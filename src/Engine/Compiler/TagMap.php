<?php
namespace Clarity\Engine\Compiler;

use Clarity\ClarityException;
use Clarity\Engine\Tokenizer;

/**
 * Every tag in a template source, in source order, with byte offsets.
 *
 * This is the one place the compiler is allowed to look for structure. Before it
 * existed, the pre-scan passes (inheritance, blocks, macros, raw PHP) ran PCRE
 * over the raw source, so a tag inside a comment or inside a string literal was
 * indistinguishable from a real one — a commented-out `{% extends %}` switched
 * the template to child mode, and `{{ "{% parent %}" }}` leaked an internal
 * source-map marker into the HTML.
 *
 * A TagMap is built from the tokenizer, which is quote-, brace- and
 * comment-aware, so those cases cannot arise. The pre-scan then asks questions
 * ("where is the first `extends`?", "which `endblock` closes this `block`?") and
 * cuts the source by byte range.
 *
 * Cutting by byte range rather than rebuilding text is deliberate: the untouched
 * bytes stay byte-identical, so every line number the compiler later reports is
 * still the author's own. Removing a tag means blanking its non-newline bytes,
 * which keeps the line count and the offsets stable too.
 *
 * @internal
 */
final class TagMap
{
    /** @var list<Tag> */
    private array $tags;

    private function __construct(private readonly string $source, array $tags)
    {
        $this->tags = $tags;
    }

    /**
     * Scan $source into a TagMap.
     *
     * A dedicated Tokenizer instance is used so this never disturbs the compiler's
     * own tokenizer, whose escaping context is carried across segments as the
     * body is compiled. Scanning here is purely lexical.
     *
     * @throws ClarityException on an unclosed tag; the tokenizer reports the line.
     */
    public static function fromSource(string $source): self
    {
        if (\trim($source) === '') {
            return new self($source, []);
        }

        $segments = (new Tokenizer())->tokenize($source);

        $tags = [];
        foreach ($segments as $segment) {
            $type = $segment[Tokenizer::KEY_TYPE];

            // Text and OUTPUT tags are not structure: text is literal, and an
            // output expression is a value. Only BLOCK tags can be directives and
            // only COMMENT tags hide text, so nothing else can ever answer a
            // structural question — and building an object for each one is pure
            // cost on the pre-scan's hot path.
            if ($type !== Tokenizer::BLOCK && $type !== Tokenizer::COMMENT) {
                continue;
            }

            $tags[] = new Tag(
                $type,
                $segment[Tokenizer::KEY_CONTENT],
                $segment[Tokenizer::KEY_LINE],
                $segment[Tokenizer::KEY_START],
                $segment[Tokenizer::KEY_END],
            );
        }

        return new self($source, $tags);
    }

    public function source(): string
    {
        return $this->source;
    }

    /** @return list<Tag> */
    public function all(): array
    {
        return $this->tags;
    }

    /**
     * The block tags whose keyword is one of $keywords, in source order.
     *
     * @param list<string> $keywords
     * @return list<Tag>
     */
    public function blocks(array $keywords): array
    {
        $match = \array_flip($keywords);

        return \array_values(\array_filter(
            $this->tags,
            static fn(Tag $tag): bool => $tag->isBlock() && isset($match[$tag->keyword()])
        ));
    }

    /** The first block tag with this keyword, or null. */
    public function first(string $keyword): ?Tag
    {
        foreach ($this->tags as $tag) {
            if ($tag->is($keyword)) {
                return $tag;
            }
        }

        return null;
    }

    /** Every block tag with this keyword. @return list<Tag> */
    public function allOf(string $keyword): array
    {
        return $this->blocks([$keyword]);
    }

    /**
     * Index of $tag in {@see all()}, or -1.
     */
    public function indexOf(Tag $tag): int
    {
        foreach ($this->tags as $i => $candidate) {
            if ($candidate === $tag) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * Pair each opener with its closer, honouring nesting.
     *
     * Returns `[openIndex, closeIndex]` pairs keyed by position in {@see all()}.
     * `{% block %}` nested in `{% block %}` pairs with its own closer, which a
     * flat search for the next `endblock` would get wrong.
     *
     * By default an opener left unpaired is reported, because for `block` and
     * `macro` that is always the author's mistake. Pass `$requireAll = false` when
     * an unpaired opener is legal — `{% call %}` without `{% endcall %}` is the
     * plain macro-call form — and the survivors are simply left out.
     *
     * @return list<array{0: int, 1: int, 2: Tag, 3: Tag}> [openIdx, closeIdx, openTag, closeTag]
     */
    public function pairs(string $opener, string $closer, bool $requireAll = true): array
    {
        $pairs = [];
        $stack = [];

        foreach ($this->tags as $i => $tag) {
            if (!$tag->isBlock()) {
                continue;
            }

            if ($tag->is($opener)) {
                $stack[] = $i;
                continue;
            }

            if ($tag->is($closer) && $stack !== []) {
                $openIdx = \array_pop($stack);
                $pairs[] = [$openIdx, $i, $this->tags[$openIdx], $tag];
            }
        }

        // Report the survivors rather than silently dropping them: an unclosed
        // opener is the author's mistake, and the message is more useful with a
        // line number than with the half-compiled output it would otherwise cause.
        if ($requireAll && $stack !== []) {
            $open = $this->tags[\array_pop($stack)];

            throw new ClarityException(
                "Unclosed '{% {$opener} %}' tag: add '{% {$closer} %}'.",
                '',
                $open->line
            );
        }

        return $pairs;
    }

    /**
     * A copy of the source with the given byte ranges removed.
     *
     * The bytes inside each range are replaced by spaces, except newlines, which
     * are kept. Two consequences, both wanted:
     *
     *  - every surviving byte keeps its offset, so the tag list stays valid;
     *  - every line keeps its number, so a later error still points at the line
     *    the author wrote.
     *
     * Removing a tag leaves its surrounding text adjacent, which is what the
     * inheritance merge and the macro extractor both need.
     *
     * @param list<array{0: int, 1: int}> $ranges half-open [start, end) offsets
     */
    public function without(array $ranges): string
    {
        if ($ranges === []) {
            return $this->source;
        }

        // Sort descending so earlier offsets stay valid while splicing.
        \usort($ranges, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

        $out = $this->source;
        foreach ($ranges as [$start, $end]) {
            $length = $end - $start;
            if ($length <= 0) {
                continue;
            }

            $removed = \substr($out, $start, $length);
            $blanked = (string) \preg_replace('/[^\n]/', ' ', $removed);

            $out = \substr($out, 0, $start) . $blanked . \substr($out, $end);
        }

        return $out;
    }

    /**
     * The source with a single tag removed (see {@see without()}).
     */
    public function withoutTag(Tag $tag): string
    {
        return $this->without([[$tag->start, $tag->end]]);
    }

    /**
     * The inner source of a pair: everything between the opener and its closer.
     *
     * Used for block bodies. Offsets are absolute, so a caller can slice further
     * inside the returned text only by re-basing — prefer {@see innerOf()} when
     * the offsets matter.
     */
    public function between(Tag $open, Tag $close): string
    {
        return \substr($this->source, $open->end, $close->start - $open->end);
    }

    /**
     * The inner source of a pair with its absolute offset, for callers that need
     * to map a position inside it back to the template.
     *
     * @return array{0: string, 1: int}
     */
    public function innerOf(Tag $open, Tag $close): array
    {
        return [$this->between($open, $close), $open->end];
    }

    /**
     * The tags lying inside a slice of this map's source, rebased onto it.
     *
     * A block's content is a substring of the layout — which this map has already
     * scanned. `mergeBlocks()` recurses into that content, and scanning it again
     * repeats work on bytes the map already understood. This returns the same
     * tags the substring would scan to, so the recursion can reuse them.
     *
     * Only complete tags inside the slice are kept: a tag straddling a boundary
     * cannot exist, because the bound is always a tag boundary (`between()`).
     * Offsets are rebased so the result describes the slice, not the parent.
     *
     * @param int $start Absolute offset of the slice in {@see $source}.
     * @param int $end   Absolute offset one past its last byte.
     */
    public function sliceTags(int $start, int $end): array
    {
        $tags = [];

        foreach ($this->tags as $tag) {
            if ($tag->start < $start) {
                continue;
            }

            if ($tag->end > $end) {
                break;
            }

            $tags[] = new Tag(
                $tag->type,
                $tag->content,
                $tag->line,
                $tag->start - $start,
                $tag->end - $start,
            );
        }

        return $tags;
    }

    /**
     * A map over a slice of this source, built from the tags already scanned.
     *
     * See {@see sliceTags()} for why this is not a second scan.
     *
     * @param int $start Absolute offset of the slice in {@see $source}.
     * @param int $end   Absolute offset one past its last byte.
     */
    public function slice(int $start, int $end, string $source): self
    {
        return new self($source, $this->sliceTags($start, $end));
    }
}

<?php
namespace Clarity\Engine\Compiler;

use Clarity\ClarityException;
use Clarity\Engine\Tokenizer;

/**
 * One scanned tag, as the pre-scan sees it.
 *
 * A tag is `{% … %}` (BLOCK), `{{ … }}` (OUTPUT) or `{# … #}` (COMMENT), with the
 * byte range it occupied in the source. Only BLOCK tags carry a keyword; the
 * pre-scan only ever needs to look at block tags, and never at text.
 *
 * @internal
 */
final class Tag
{
    /**
     * @param int    $type    One of the Tokenizer::TEXT/OUTPUT/BLOCK/COMMENT constants.
     * @param string $content The tag's inner text, trimmed.
     * @param int    $line    1-based line the tag starts on.
     * @param int    $start   Byte offset of the opening delimiter.
     * @param int    $end     Byte offset just past the closing delimiter.
     */
    public function __construct(
        public readonly int $type,
        public readonly string $content,
        public readonly int $line,
        public readonly int $start,
        public readonly int $end,
    ) {
    }

    public function isBlock(): bool
    {
        return $this->type === Tokenizer::BLOCK;
    }

    public function isComment(): bool
    {
        return $this->type === Tokenizer::COMMENT;
    }

    /**
     * The lowercased first word of a block tag, or '' for anything else.
     *
     * `{% endblock %}` -> "endblock", `{% if x %}`, -> "if". Matching is on the
     * whole word, so `{% endforelse %}` never reads as `endfor`.
     */
    public function keyword(): string
    {
        if (!$this->isBlock()) {
            return '';
        }

        if (\preg_match('/^([A-Za-z_][A-Za-z0-9_]*)/', $this->content, $m) !== 1) {
            return '';
        }

        return \strtolower($m[1]);
    }

    /** Whether this is a block tag whose keyword is $keyword. */
    public function is(string $keyword): bool
    {
        return $this->keyword() === $keyword;
    }

    /**
     * The tag's content with its first word removed and trimmed — the argument
     * text a directive parser wants.
     */
    public function rest(): string
    {
        $content = $this->content;
        if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', $content, $m) !== 1) {
            return '';
        }

        return \trim(\substr($content, \strlen($m[0])));
    }
}

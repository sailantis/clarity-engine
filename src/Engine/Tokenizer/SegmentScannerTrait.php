<?php

namespace Clarity\Engine\Tokenizer;

use Clarity\ClarityException;

/**
 * Extracted from Clarity\Engine\Tokenizer to keep each file small. See that class for docs.
 */
trait SegmentScannerTrait
{

    // -------------------------------------------------------------------------
    // Segment splitting
    // -------------------------------------------------------------------------

    /**
     * Split a raw template source into an ordered array of segments.
     *
     * Tag boundaries are located by a quote-aware, brace-depth-aware scanner
     * rather than a single flat regex. A closing delimiter can appear inside a
     * string literal (`{{ '}}' }}`), or a brace in the expression can contain
     * one (`{{ user{k}}}` closes after `user{k}`, not after `user{k`).
     *
     * Each element is an array keyed by the KEY_TYPE, KEY_CONTENT and KEY_LINE
     * constants. The type is TEXT, OUTPUT, BLOCK or COMMENT. The line is the
     * 1-based line where the segment starts.
     *
     * KEY_START and KEY_END give the segment's half-open byte range in $source.
     * They exist so a caller can cut the source exactly — the pre-scan passes
     * remove inheritance and macro tags by byte range, which keeps the surviving
     * text byte-identical and every line number intact. A TEXT segment that was
     * whitespace-collapsed still reports its ORIGINAL extent, so slicing by
     * offsets never loses a newline the line arithmetic depends on.
     *
     * @param string $source Raw template source.
     * @return array<int, array{int, string, int, int, int}>
     * @throws ClarityException When a tag is opened and never closed. Stray
     *                          closing delimiters in text are emitted as text.
     */
    public function tokenize(string $source): array
    {
        // All opener candidates in ONE regex pass. Openers that turn out to sit
        // inside a previous tag's content (e.g. a literal `{{` in a string) are
        // skipped by the $pos guard below, so this stays correct while paying
        // for a single PCRE invocation rather than one per tag.
        if (!\preg_match_all('/\{\{|\{%|\{#/', $source, $matches, \PREG_OFFSET_CAPTURE)) {
            return [
                [
                    self::KEY_TYPE    => self::TEXT,
                    self::KEY_CONTENT => \trim($source),
                    self::KEY_LINE    => 1,
                    self::KEY_START   => 0,
                    self::KEY_END     => \strlen($source),
                ]
            ];
        }

        $segments     = [];
        $sourceLen    = \strlen($source);
        $line         = 1;
        $pos          = 0;
        $trimNextText = false;
        // Whether the text run being assembled starts right after an OUTPUT
        // tag. Two output tags are the one pair whose separating line break is
        // still one word gap; next to a directive a line break is layout.
        $prevWasOutput = false;
        // Whether the source line the next run starts on already carries
        // content. A whitespace-only run after content is a word gap; the same
        // run at the start of a line is indentation. See the text-run branch.
        $lineHasContent = false;
        // Set while inside `{% verbatim %}…{% endverbatim %}`: the offset of the
        // closing tag. Candidates before it are literal text, never tags.
        $verbatimEnd = null;

        foreach ($matches[0] as [$opener, $tagPos]) {
            if ($tagPos < $pos) {
                continue; // opener inside the content of an already-consumed tag
            }

            // Inside a verbatim block everything up to the closing tag is literal
            // text, so an inner `{{ }}` or `{% %}` must not be seen as a tag.
            if ($verbatimEnd !== null) {
                if ($tagPos < $verbatimEnd) {
                    continue;
                }

                $verbatimEnd = null;
            }

            switch ($opener) {
                case '{{':
                    $type = self::OUTPUT;
                    break;
                case '{%':
                    $type = self::BLOCK;
                    break;
                default:
                    $type = self::COMMENT;
                    break;
            }

            // Whitespace control: `{%-` (and `{{-`, `{#-`) suppress the
            // whitespace immediately BEFORE the tag; a `-` before the closer
            // suppresses the whitespace immediately AFTER it.
            $trimBefore = ($source[$tagPos + 2] ?? '') === '-';
            $beforePos  = $tagPos;

            if ($trimBefore) {
                // `{%-` consumes the whitespace up to $beforePos. Extend it
                // leftwards over spaces, tabs and newlines, but never over the
                // previous tag's closing delimiter — which is what keeps
                // `{% set a = 1 -%}{%- if x %}` from swallowing the assignment.
                $b = $beforePos;
                while ($b > $pos && \str_contains(" \t\r\n", $source[$b - 1])) {
                    $b--;
                }
                $beforePos = $b;
            }

            if ($beforePos > $pos) {
                $rawText = \substr($source, $pos, $beforePos - $pos);
                $text    = $rawText;
                if ($trimNextText) {
                    $text = self::trimLeftWhitespace($text);
                }
                // A whitespace-only run is a word gap, not layout, when the line
                // it sits on already carries content; at the start of a line it
                // is indentation. Two output tags are the exception that ignores
                // the line: a break between them is still one word gap.
                if (self::hasVisibleText($text)) {
                    // carries content of its own: keep it as written
                } elseif ($trimNextText) {
                    // a `-` marker on the previous tag already claimed this run
                    $text = '';
                } elseif (($prevWasOutput && $type === self::OUTPUT)
                    || (!\str_contains($text, "\n") && $lineHasContent)
                ) {
                    $text = ' ';
                } else {
                    $text = '';
                }
                if ($text !== '') {
                    $segments[] = [
                        self::KEY_TYPE    => self::TEXT,
                        self::KEY_CONTENT => $text,
                        self::KEY_LINE    => $line,
                        self::KEY_START   => $pos,
                        self::KEY_END     => $beforePos,
                    ];
                }
                // Line arithmetic uses the RAW run: a collapsed gap must not
                // change which line the segments after it are attributed to.
                $line += \substr_count($rawText, "\n");
                $lastBreak      = \strrpos($rawText, "\n");
                $lineHasContent = self::hasVisibleText(
                    $lastBreak === false ? $rawText : \substr($rawText, $lastBreak + 1)
                );
            }

            $innerStart = $tagPos + 2;
            if ($trimBefore) {
                $innerStart++;
            }

            if ($type === self::COMMENT) {
                $close = \strpos($source, '#}', $innerStart);
                if ($close === false) {
                    throw new ClarityException(
                        'Unclosed comment tag opened on template line ' . $line
                            . ": no matching '#}' before the end of the template.",
                        '',
                        $line
                    );
                }
                $end = $close + 2;
            } else {
                $closer = $type === self::OUTPUT ? '}}' : '%}';

                // A `{% php %}` body is PHP, not template syntax: `$a["k"]` is an
                // index and `if (…) {` is a block opener, so brace tracking cannot
                // apply. Its closer is the next `%}` outside a quoted PHP string,
                // which is what keeps `echo "100%}";` intact.
                $close = $this->isPhpTag($source, $innerStart)
                    ? self::findPhpTagClose($source, $innerStart, $sourceLen)
                    : self::findTagClose($source, $innerStart, $sourceLen, $closer);

                if ($close === null) {
                    throw new ClarityException(
                        'Unclosed ' . ($type === self::OUTPUT ? 'output' : 'block')
                            . ' tag opened on template line ' . $line
                            . ": no matching '{$closer}' before the end of the template.",
                        '',
                        $line
                    );
                }
                $end = $close + 2;
            }

            // A `-` glued to the closer suppresses following whitespace.
            $trimAfter    = ($source[$end - 3] ?? '') === '-';
            $trimNextText = $trimAfter;

            $contentEnd = $end - 2;
            if ($trimAfter) {
                $contentEnd--;
            }

            $segments[] = [
                self::KEY_TYPE    => $type,
                self::KEY_CONTENT => \trim(\substr($source, $innerStart, $contentEnd - $innerStart)),
                self::KEY_LINE    => $line,
                self::KEY_START   => $tagPos,
                self::KEY_END     => $end,
            ];

            // Line arithmetic uses the tag's own source: a tag may span lines.
            $tagSource = \substr($source, $tagPos, $end - $tagPos);
            $line     += \substr_count($tagSource, "\n");
            if (\str_contains($tagSource, "\n")) {
                // the run after this tag starts on a fresh line
                $lineHasContent = false;
            }
            $pos = $end;
            $prevWasOutput = $type === self::OUTPUT;

            // Entering `{% verbatim %}`: find its closer now and skip every
            // candidate before it. Being a scanner mode (rather than a pre-pass)
            // is what makes whitespace control and comments keep working around
            // the block, and what stops the pre-scan ever seeing its contents.
            if (
                $type === self::BLOCK
                && \preg_match('/^verbatim\b/i', \trim(\substr($source, $innerStart, $contentEnd - $innerStart))) === 1
            ) {
                $verbatimEnd = self::findVerbatimEnd($source, $end, $sourceLen);
            }
        }

        if ($pos < $sourceLen) {
            $rest = \substr($source, $pos);
            if ($trimNextText) {
                $rest = self::trimLeftWhitespace($rest);
            }
            if (self::hasVisibleText($rest)) {
                $segments[] = [
                    self::KEY_TYPE    => self::TEXT,
                    self::KEY_CONTENT => $rest,
                    self::KEY_LINE    => $line,
                    self::KEY_START   => $pos,
                    self::KEY_END     => $sourceLen,
                ];
            }
        }

        return $segments;
    }

    /**
     * Offset where the `{% endverbatim %}` that closes a verbatim block BEGINS,
     * or $len when the block is never closed.
     *
     * The returned offset is the boundary: every tag candidate before it is
     * literal text, and the closer itself (at or after it) is scanned as a normal
     * block tag again, which is what lets whitespace control apply to it.
     *
     * A verbatim block is deliberately NOT nestable: the first `endverbatim`
     * closes it, as in Volt and Twig. Otherwise `{% verbatim %}` inside a verbatim
     * block would be literal text, which is more surprising than "first closer
     * wins".
     *
     * Returning $len for an unclosed block means its contents run to the end of
     * the template — the block's whole point is to accept anything, so refusing it
     * would defeat the feature.
     */
    private static function findVerbatimEnd(string $source, int $from, int $len): int
    {
        if (\preg_match('/\{%-?\s*endverbatim\b/i', $source, $m, \PREG_OFFSET_CAPTURE, $from) !== 1) {
            return $len;
        }

        return $m[0][1];
    }

    /**
     * Whether the tag whose inner content starts at $innerStart is `{% php %}`.
     *
     * $innerStart sits just past the opener, which is `{%` or `{%-`. This is a
     * lexical peek, not a parse: skip the optional whitespace-control `-` and
     * whitespace, then require the whole word `php`.
     */
    private function isPhpTag(string $source, int $innerStart): bool
    {
        foreach ([2, 3] as $back) {
            $at = $innerStart - $back;
            if ($at < 0 || \substr($source, $at, 2) !== '{%') {
                continue;
            }

            $probe = \ltrim(\substr($source, $at + 2, 8), "-\t\r\n ");

            return \strncasecmp($probe, 'php', 3) === 0
                && \preg_match('/^\w/', \substr($probe, 3)) !== 1;
        }

        return false;
    }

    /**
     * Locate the `%}` that ends a `{% php … %}` body.
     *
     * A PHP body cannot use the brace-depth rule: `$a["k"]` and `if (…) {` are
     * ordinary PHP, and treating them as template literals makes the closer
     * unreachable. What does matter is a `%}` inside a quoted PHP string, so the
     * scan honours single and double quotes with backslash escapes and takes the
     * first `%}` outside them.
     */
    private static function findPhpTagClose(string $source, int $from, int $len): ?int
    {
        $i = $from;

        while ($i < $len) {
            $ch = $source[$i];

            if ($ch === "'" || $ch === '"') {
                $i = self::skipQuoted($source, $i, $len, $ch);
                continue;
            }

            if ($ch === '%' && ($source[$i + 1] ?? '') === '}') {
                return $i;
            }

            $i++;
        }

        return null;
    }

    /**
     * Advance past a quoted run, honouring backslash escapes.
     *
     * Used for a PHP body, where the only quote that matters is the author's own.
     *
     * @return int Offset just past the closing quote, or $len when unterminated.
     */
    private static function skipQuoted(string $source, int $i, int $len, string $quote): int
    {
        $i++;

        while ($i < $len) {
            if ($source[$i] === '\\') {
                $i += 2;
                continue;
            }

            if ($source[$i] === $quote) {
                return $i + 1;
            }

            $i++;
        }

        return $len;
    }

    /**
     * Strip leading whitespace (spaces, tabs, newlines) from a text segment.
     */
    private static function trimLeftWhitespace(string $text): string
    {
        return \ltrim($text, " \t\r\n");
    }

    /**
     * Whether a text segment carries anything other than whitespace.
     *
     * Equivalent to `\trim($segment) !== ''` but without materialising the
     * trimmed copy, which matters because generated pages run to hundreds of
     * kilobytes and a `trim()` of every text run shows up in the compile cost.
     */
    private static function hasVisibleText(string $segment): bool
    {
        return \strspn($segment, " \t\n\r\0\x0B") < \strlen($segment);
    }

    /**
     * Locate a tag's closing delimiter, ignoring delimiters that appear inside
     * a string literal and braces nested in a collection literal.
     *
     * @param string $source Full template source.
     * @param int    $from   Offset just past the two-character opener.
     * @param int    $len    Length of $source.
     * @param string $closer Two-character closer ('}}' or '%}').
     * @return int|null Offset of the closer's first character, or null when the
     *                  source ends before a balanced closer is found.
     */
    private static function findTagClose(string $source, int $from, int $len, string $closer): ?int
    {
        // Fast path: most tags contain no quote and no brace, so the first closer
        // found by strpos is the answer. One bulk scan from $from decides that
        // without entering the loop below.
        $firstCloser = \strpos($source, $closer, $from);
        if ($firstCloser === false) {
            return null;
        }

        // Characters that can affect the scan. Everything else is skipped in
        // bulk: strcspn returns the length of the run that contains none of
        // them, so a long literal string costs one engine call, not one PHP
        // loop iteration per byte. The closer's own characters are folded in
        // (duplicates are harmless).
        $special = "\"'{" . $closer;
        $i       = $from + \strcspn($source, $special, $from, $firstCloser - $from);

        if ($i >= $firstCloser) {
            return $firstCloser;
        }

        $depth = 0;
        $c1    = $closer[0];
        $c2    = $closer[1];

        while ($i < $len) {
            $i += \strcspn($source, $special, $i, $len - $i);
            if ($i >= $len) {
                break;
            }

            $ch = $source[$i];

            if ($ch === "'" || $ch === '"') {
                $i = self::skipStringLiteral($source, $i, $len);
                continue;
            }

            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                if ($depth > 0) {
                    $depth--;
                } elseif ($c1 === '}' && ($source[$i + 1] ?? '') === $c2) {
                    return $i;
                }
            } elseif ($depth === 0 && $ch === $c1 && ($source[$i + 1] ?? '') === $c2) {
                return $i;
            }

            $i++;
        }

        return null;
    }

    /**
     * Advance past a quoted string literal. $i must point at the opening quote.
     * Backslash escapes are honoured; an unterminated literal runs to the end.
     *
     * @return int Offset just past the closing quote, or $len when unterminated.
     */
    private static function skipStringLiteral(string $source, int $i, int $len): int
    {
        $quote = $source[$i];
        $i++;

        while ($i < $len) {
            $ch = $source[$i];
            if ($ch === '\\') {
                $i += 2;
                continue;
            }
            if ($ch === $quote) {
                return $i + 1;
            }
            $i++;
        }

        return $len;
    }
}

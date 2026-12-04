<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\Engine\Compiler\TagMap;
use Clarity\Engine\Tokenizer;
use PHPUnit\Framework\TestCase;

/**
 * TagMap is the single authority for structure. Its contract is narrow on
 * purpose: it reports TAGS, never text, so a caller cannot accidentally treat a
 * commented-out or quoted tag as real.
 */
final class TagMapTest extends TestCase
{
    public function testTextIsNeverATag(): void
    {
        $map = TagMap::fromSource('plain text with { braces } and a lone } or { in words');

        self::assertSame([], $map->all());
    }

    public function testCommentHidesItsContentsFromStructure(): void
    {
        $map = TagMap::fromSource('a{# {% extends "l" %} {% block x %}{% endblock %} #}b');

        self::assertNull($map->first('extends'));
        self::assertNull($map->first('block'));
        self::assertCount(1, $map->all());
        self::assertTrue($map->all()[0]->isComment());
    }

    public function testTagInsideOutputStringIsNotStructure(): void
    {
        // An output expression is a value, never a directive. TagMap only carries
        // BLOCK and COMMENT tags, so the whole thing is invisible to structure.
        $map = TagMap::fromSource('{{ "{% block b %}x{% endblock %}" }}');

        self::assertSame([], $map->all());
        self::assertNull($map->first('block'));
    }

    public function testTagsAreReportedWithByteOffsets(): void
    {
        $source = 'a{% if x %}b{% endif %}';
        $map    = TagMap::fromSource($source);
        $tags   = $map->all();

        self::assertCount(2, $tags);
        self::assertSame('if', $tags[0]->keyword());
        self::assertSame('{% if x %}', \substr($source, $tags[0]->start, $tags[0]->end - $tags[0]->start));
        self::assertSame('endif', $tags[1]->keyword());
    }

    public function testKeywordMatchingIsWholeWordOnly(): void
    {
        $map = TagMap::fromSource('{% endforelse %}{% endfor %}');
        $tags = $map->all();

        self::assertSame('endforelse', $tags[0]->keyword());
        self::assertSame('endfor', $tags[1]->keyword());
        self::assertFalse($tags[0]->is('endfor'));
    }

    public function testRestReturnsTheArgumentText(): void
    {
        $map = TagMap::fromSource('{% block   content   %}');

        self::assertSame('content', $map->all()[0]->rest());
    }

    public function testPairingHonoursNesting(): void
    {
        $source = '{% block a %}{% block b %}{% endblock %}{% endblock %}';
        $map    = TagMap::fromSource($source);
        $pairs  = $map->pairs('block', 'endblock');

        self::assertCount(2, $pairs);

        // The INNER pair closes first; a flat "next endblock" search would have
        // paired the outer opener with the inner closer.
        self::assertSame('b', $pairs[0][2]->rest());
        self::assertSame('a', $pairs[1][2]->rest());
        self::assertSame('', $map->between($pairs[0][2], $pairs[0][3]));
    }

    public function testUnclosedOpenerIsReportedWithItsLine(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("Unclosed '{% macro %}' tag: add '{% endmacro %}'.");

        TagMap::fromSource("a\nb\n{% macro m() %}x")->pairs('macro', 'endmacro');
    }

    public function testUnpairedOpenerIsSkippedWhenNotRequired(): void
    {
        // `{% call %}` without `{% endcall %}` is the plain macro-call form, so a
        // caller asks for leniency rather than getting an error.
        $map = TagMap::fromSource('{% call m() %}');

        self::assertSame([], $map->pairs('call', 'endcall', false));
    }

    public function testStrayCloserIsIgnoredByPairing(): void
    {
        $map = TagMap::fromSource('{% endblock %}{% block b %}{% endblock %}');

        self::assertCount(1, $map->pairs('block', 'endblock'));
    }

    public function testWithoutTagPreservesLengthAndLineCount(): void
    {
        $source = "a\n{% block x %}\nb\n{% endblock %}\nc";
        $map    = TagMap::fromSource($source);
        $block  = $map->first('block');
        $cut    = $map->withoutTag($block);

        self::assertSame(\strlen($source), \strlen($cut), 'Offsets must survive a removal.');
        self::assertSame(\substr_count($source, "\n"), \substr_count($cut, "\n"), 'Line numbers must survive a removal.');
        self::assertStringNotContainsString('{% block x %}', $cut);
        self::assertStringContainsString('a', $cut);
        self::assertStringContainsString('b', $cut);
    }

    public function testRemovingBothTagsOfAPairJoinsTheText(): void
    {
        $source = 'x{% if a %}y{% endif %}z';
        $map    = TagMap::fromSource($source);
        $cut    = $map->without([[$map->all()[0]->start, $map->all()[0]->end], [$map->all()[1]->start, $map->all()[1]->end]]);

        self::assertSame('x' . \str_repeat(' ', 10) . 'y' . \str_repeat(' ', 11) . 'z', $cut);
    }

    public function testEmptySourceProducesAnEmptyMap(): void
    {
        self::assertSame([], TagMap::fromSource('')->all());
        self::assertSame([], TagMap::fromSource("  \n  ")->all());
    }

    public function testBlocksFiltersByKeywordInSourceOrder(): void
    {
        $map = TagMap::fromSource('{% if a %}{% set x = 1 %}{% elseif b %}{% endif %}');

        self::assertCount(2, $map->blocks(['if', 'elseif']));
        self::assertSame('if', $map->blocks(['if', 'elseif'])[0]->keyword());
        self::assertSame('elseif', $map->blocks(['if', 'elseif'])[1]->keyword());
    }

    /**
     * A slice must answer exactly what a fresh scan of the same bytes would, and
     * with offsets relative to the slice — that equivalence is what lets the
     * inheritance merge reuse a parent scan instead of re-scanning a block body.
     */
    public function testSliceMatchesAFreshScanOfTheSameBytes(): void
    {
        $source = '{% block outer %}<p>x</p>{% block inner %}{% if a %}y{% endif %}{% endblock %}{% endblock %}';
        $map    = TagMap::fromSource($source);

        $open  = $map->first('block');
        $close = $map->blocks(['endblock'])[\count($map->blocks(['endblock'])) - 1];

        $start      = $open->end;
        $end        = $close->start;
        $sliceText  = \substr($source, $start, $end - $start);
        $slice      = $map->slice($start, $end, $sliceText);
        $fresh      = TagMap::fromSource($sliceText);

        self::assertCount(\count($fresh->all()), $slice->all());

        foreach ($fresh->all() as $i => $expected) {
            $actual = $slice->all()[$i];
            self::assertSame($expected->keyword(), $actual->keyword());
            self::assertSame($expected->content, $actual->content);
            self::assertSame($expected->start, $actual->start, 'offsets are rebased onto the slice');
            self::assertSame($expected->end, $actual->end);
        }
    }

    public function testSliceExcludesTagsOutsideItsBounds(): void
    {
        $source = '{% block a %}in{% endblock %}{% block b %}out{% endblock %}';
        $map    = TagMap::fromSource($source);

        // Bound a slice to the first block's content only.
        $slice = $map->slice(13, 15, 'in');

        self::assertSame([], $slice->all());
        self::assertSame('in', $slice->source());
    }
}

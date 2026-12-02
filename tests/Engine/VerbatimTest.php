<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * `{% verbatim %}…{% endverbatim %}` renders its body literally.
 *
 * Before this existed there was NO way to put a template tag in text. Documentation
 * pages that show template syntax had to write `&#123;% block %&#125;`, which is
 * the only reason this project's own views are full of entities.
 *
 * It is implemented as a SCANNER mode rather than a pre-pass. That is what makes
 * it compose: whitespace control, comments and inheritance keep working around
 * the block, and the pre-scan never sees its contents, so a `{% block %}`
 * written inside a verbatim block can never be mistaken for a real one.
 */
final class VerbatimTest extends TestCase
{
    private static int $seq = 0;

    /**
     * @param array<string,mixed> $vars
     */
    private static function render(string $template, array $vars = []): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_verbatim_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader(['t' => $template]));

        return $engine->render('t', $vars);
    }

    public function testBodyIsRenderedLiterally(): void
    {
        self::assertSame('{{ x }}', self::render('{% verbatim %}{{ x }}{% endverbatim %}'));
    }

    public function testSurroundingTextIsUnaffected(): void
    {
        self::assertSame('a{{ x }}b', self::render('a{% verbatim %}{{ x }}{% endverbatim %}b'));
    }

    public function testDirectivesInsideAreLiteral(): void
    {
        $out = self::render('{% verbatim %}{% block b %}x{% endblock %}{% endverbatim %}');

        self::assertSame('{% block b %}x{% endblock %}', $out);
    }

    public function testOutputExpressionDoesNotReadTheScope(): void
    {
        // The whole point: `{{ user.name }}` is text, not a lookup.
        $out = self::render('{% verbatim %}{{ user.name }}{% endverbatim %}', ['user' => ['name' => 'Ada']]);

        self::assertSame('{{ user.name }}', $out);
    }

    public function testTrimAfterTheOpenerIsHonoured(): void
    {
        self::assertSame('a{{ x }}', self::render('a{% verbatim -%}   {{ x }}{% endverbatim %}'));
    }

    public function testTrimBeforeTheCloserIsHonoured(): void
    {
        self::assertSame('{{ x }}b', self::render('{% verbatim %}{{ x }}   {%- endverbatim %}b'));
    }

    public function testKeywordIsCaseInsensitive(): void
    {
        self::assertSame('{{ x }}', self::render('{% VERBATIM %}{{ x }}{% ENDVERBATIM %}'));
    }

    public function testBlockIsNotNestable(): void
    {
        // The first `endverbatim` closes it, so the inner opener is literal text.
        self::assertSame('A{% verbatim %}B', self::render('{% verbatim %}A{% verbatim %}B{% endverbatim %}'));
    }

    public function testUnclosedBlockRunsToTheEndOfTheTemplate(): void
    {
        self::assertSame('a{{ x }}', self::render('a{% verbatim %}{{ x }}'));
    }

    public function testFollowingDirectivesStillCompile(): void
    {
        self::assertSame('{{ x }}Y', self::render('{% verbatim %}{{ x }}{% endverbatim %}{% if true %}Y{% endif %}'));
    }

    public function testCommentsAroundTheBlockStillWork(): void
    {
        self::assertSame('a{{ x }}b', self::render('a{# c #}{% verbatim %}{{ x }}{% endverbatim %}{# d #}b'));
    }

    public function testUnbalancedBracesInsideAreLiteral(): void
    {
        // A verbatim body may contain anything, including the delimiters alone.
        self::assertSame('{{ }} {% %} {# #}', self::render('{% verbatim %}{{ }} {% %} {# #}{% endverbatim %}'));
    }

    public function testVerbatimInsideAParentBlockIsLiteral(): void
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_verbatim_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader([
            'layout' => '[{% block c %}P{% endblock %}]',
            'page'   => '{% extends "layout" %}{% block c %}{% verbatim %}{% parent %}{% endverbatim %}{% endblock %}',
        ]));

        // `{% parent %}` is documented syntax, printed as text rather than expanded.
        self::assertSame('[{% parent %}]', $engine->render('page'));
    }
}

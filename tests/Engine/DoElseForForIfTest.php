<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * `{% do %}`, `{% elsefor %}`, and `{% for … if … %}`.
 *
 * `{% elsefor %}` is Volt's keyword (Twig has no such thing). It is not merely an
 * alias for `{% else %}`: `{% else %}` must be depth-disambiguated because it is
 * also the `if`'s fallback, whereas `elsefor` can only ever mean the loop.
 *
 * `{% for … if … %}` is evaluated PER ITERATION — the condition wraps the body
 * inside the loop, which is what Twig 2 did (`IfNode` around the body) and why the
 * reading order works. Twig 3 removed it because the `loop` variable lies under a
 * condition; Clarity has no `loop` variable, so the objection does not apply.
 */
final class DoElseForForIfTest extends TestCase
{
    private static int $seq = 0;

    /**
     * @param array<string,mixed> $vars
     */
    private static function render(string $template, array $vars = []): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_do_elsefor_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader(['t' => $template]));

        return $engine->render('t', $vars);
    }

    // -- do -------------------------------------------------------------------

    public function testDoEvaluatesWithoutPrinting(): void
    {
        self::assertSame('ok', self::render('{% do 1 + 1 %}ok'));
    }

    public function testDoNeedsAnExpression(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% do %}' needs an expression");

        self::render('{% do %}');
    }

    public function testDoStillObeysThePolicy(): void
    {
        // A side effect that the sandbox forbids stays forbidden.
        $this->expectException(ClarityException::class);

        self::render('{% do exec("ls") %}');
    }

    // -- elsefor --------------------------------------------------------------

    public function testElseForRendersWhenTheSequenceIsEmpty(): void
    {
        self::assertSame('EMPTY', self::render('{% for i in [] %}x{% elsefor %}EMPTY{% endfor %}'));
    }

    public function testElseForIsSkippedWhenTheLoopRuns(): void
    {
        self::assertSame('1', self::render('{% for i in [1] %}{{ i }}{% elsefor %}EMPTY{% endfor %}'));
    }

    public function testElseForWorksOnARangeLoop(): void
    {
        self::assertSame('EMPTY', self::render('{% for i in 1...1 %}x{% elsefor %}EMPTY{% endfor %}'));
    }

    public function testElseForOutsideALoopIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% elsefor %}' is only valid inside a '{% for %}' loop");

        self::render('{% elsefor %}');
    }

    public function testElseAndElseForCannotBothBeUsed(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage('may only take one');

        self::render('{% for i in [] %}x{% else %}y{% elsefor %}z{% endfor %}');
    }

    public function testElseForMustFollowAnyOpenConditional(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("must come after the '{% endif %}'");

        self::render('{% for i in [] %}{% if true %}x{% elsefor %}EMPTY{% endif %}{% endfor %}');
    }

    // -- for ... if -----------------------------------------------------------

    public function testForIfFiltersPerIteration(): void
    {
        self::assertSame('135', self::render('{% for i in 1..5 if i % 2 == 1 %}{{ i }}{% endfor %}'));
    }

    public function testForIfOverAForeach(): void
    {
        self::assertSame('12', self::render('{% for u in users if u %}{{ u }}{% endfor %}', ['users' => [1, 0, 2]]));
    }

    public function testForIfFiresElseForWhenNothingMatches(): void
    {
        // The useful definition: the body never rendered, whether the source was
        // empty or nothing matched. This is what `elsefor` buys over `else`.
        self::assertSame('NONE', self::render('{% for i in 1..3 if i > 9 %}{{ i }}{% elsefor %}NONE{% endfor %}'));
    }

    public function testForIfFiresElseForOnAnEmptySource(): void
    {
        self::assertSame('NONE', self::render('{% for i in [] if i %}{{ i }}{% elsefor %}NONE{% endfor %}'));
    }

    public function testForIfWorksWithAPlainElse(): void
    {
        self::assertSame('E', self::render('{% for i in 1..3 if i > 9 %}{{ i }}{% else %}E{% endfor %}'));
    }

    public function testBreakInsideAFilteredLoopStillTargetsTheLoop(): void
    {
        // The filter compiles to `if (…):` inside the loop, so `break` binds to the
        // `foreach`/`for`, not to the `if`.
        self::assertSame('12', self::render(
            '{% for i in 1..5 if i %}{% if i > 2 %}{% break %}{% endif %}{{ i }}{% endfor %}'
        ));
    }

    public function testContinueInsideAFilteredLoop(): void
    {
        self::assertSame('1345', self::render(
            '{% for i in 1..5 if i %}{% if i == 2 %}{% continue %}{% endif %}{{ i }}{% endfor %}'
        ));
    }

    public function testForIfConditionSeesEachIterationVariable(): void
    {
        self::assertSame('bb', self::render(
            '{% for x in items if x == "b" %}{{ x }}{% endfor %}',
            ['items' => ['a', 'b', 'b']]
        ));
    }

    public function testNestedFilteredLoops(): void
    {
        $out = self::render(
            '{% for a in 1..2 if a %}{% for b in 1..2 if b %}{{ a }}{{ b }};{% endfor %}{% endfor %}'
        );

        self::assertSame('11;12;21;22;', $out);
    }

    public function testFilteredLoopInsideAnIfStillClosesCorrectly(): void
    {
        $out = self::render('{% if true %}{% for i in 1..2 if i %}{{ i }}{% endfor %}{% endif %}');

        self::assertSame('12', $out);
    }
}

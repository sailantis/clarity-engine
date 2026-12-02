<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * `{% break %}` and `{% continue %}` as built-ins.
 *
 * Clarity emits `foreach`/`for` directly for `{% for %}` and never wraps a loop
 * body in a closure, so the innermost PHP loop IS the template loop: the bare
 * keyword is correct with no rewriting.
 *
 * Before these were built in, `{% break %}` was `Unknown directive 'break'` — the
 * single most common surprise for authors coming from Twig, Blade or Volt. (Twig
 * deliberately has neither; it filters the sequence instead.)
 */
final class LoopControlTest extends TestCase
{
    private static int $seq = 0;

    /**
     * @param array<string,mixed> $vars
     */
    private static function render(string $template, array $vars = []): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_loop_control_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader(['t' => $template]));

        return $engine->render('t', $vars);
    }

    public function testBreakStopsTheLoop(): void
    {
        $out = self::render('{% for i in 1..5 %}{% if i == 3 %}{% break %}{% endif %}{{ i }}{% endfor %}');

        self::assertSame('12', $out);
    }

    public function testContinueSkipsTheRestOfTheIteration(): void
    {
        $out = self::render('{% for i in 1..5 %}{% if i == 3 %}{% continue %}{% endif %}{{ i }}{% endfor %}');

        self::assertSame('1245', $out);
    }

    public function testBreakInsideAForeach(): void
    {
        $out = self::render(
            '{% for x in items %}{% if x == "b" %}{% break %}{% endif %}{{ x }}{% endfor %}',
            ['items' => ['a', 'b', 'c']]
        );

        self::assertSame('a', $out);
    }

    public function testBreakOnlyLeavesTheInnerLoop(): void
    {
        $out = self::render(
            '{% for a in 1..2 %}{% for b in 1..3 %}{% if b == 2 %}{% break %}{% endif %}{{ a }}{{ b }};{% endfor %}{% endfor %}'
        );

        self::assertSame('11;21;', $out);
    }

    public function testContinueWorksInAStepLoop(): void
    {
        $out = self::render('{% for i in 0..10 step 5 %}{% if i == 5 %}{% continue %}{% endif %}{{ i }}{% endfor %}');

        self::assertSame('010', $out);
    }

    public function testBreakOutsideALoopIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% break %}' is only valid inside a '{% for %}' loop");

        self::render('{% break %}');
    }

    public function testContinueOutsideALoopIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% continue %}' is only valid inside a '{% for %}' loop");

        self::render('{% continue %}');
    }

    public function testBreakOutsideALoopInsideAnIfIsRejected(): void
    {
        // The guard checks for an open loop, not for any open construct.
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("only valid inside a '{% for %}' loop");

        self::render('{% if true %}{% break %}{% endif %}');
    }

    public function testBreakInAnElseBranchOfTheLoop(): void
    {
        // The loop's else branch is outside the loop body, so break is refused
        // there — the loop is already over.
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("only valid inside a '{% for %}' loop");

        self::render('{% for i in [] %}{{ i }}{% else %}{% break %}{% endfor %}');
    }

    public function testTheErrorNamesTheTemplateAndLine(): void
    {
        try {
            self::render("line1\nline2\n{% break %}");
            self::fail('expected a loop-control error');
        } catch (ClarityException $e) {
            self::assertSame('t', $e->templateName);
            self::assertSame(3, $e->templateLine);
        }
    }

    // -------------------------------------------------------------------------
    // Break levels
    // -------------------------------------------------------------------------

    /**
     * The reason levels exist: `{% break %}` inside a `{% switch %}` only leaves
     * the switch, so leaving the loop needs level 2.
     */
    public function testBreakTwoLeavesTheLoopFromInsideASwitch(): void
    {
        $out = self::render(
            '{% for row in rows %}'
            . '{% switch row %}'
            . '{% case "stop" %}{% break 2 %}'
            . '{% default %}{{ row }}'
            . '{% endswitch %}'
            . '{% endfor %}',
            ['rows' => ['a', 'stop', 'c']]
        );

        self::assertSame('a', $out);
    }

    /**
     * The contrast that makes the level meaningful: without it the loop keeps
     * going, because only the switch was left.
     */
    public function testBreakWithoutALevelOnlyLeavesTheSwitch(): void
    {
        $out = self::render(
            '{% for row in rows %}'
            . '{% switch row %}'
            . '{% case "stop" %}{% break %}'
            . '{% default %}{{ row }}'
            . '{% endswitch %}'
            . 'x'
            . '{% endfor %}',
            ['rows' => ['a', 'stop', 'c']]
        );

        self::assertSame('axxcx', $out);
    }

    public function testBreakTwoLeavesBothNestedLoops(): void
    {
        $out = self::render(
            '{% for a in 1..3 %}{% for b in 1..3 %}'
            . '{% if b == 2 %}{% break 2 %}{% endif %}{{ a }}{{ b }};'
            . '{% endfor %}{% endfor %}'
        );

        self::assertSame('11;', $out);
    }

    public function testBreakOneIsTheSameAsBareBreak(): void
    {
        $bare = self::render(
            '{% for a in 1..2 %}{% for b in 1..2 %}{% break %}{{ a }}{{ b }}{% endfor %}{% endfor %}'
        );
        $one = self::render(
            '{% for a in 1..2 %}{% for b in 1..2 %}{% break 1 %}{{ a }}{{ b }}{% endfor %}{% endfor %}'
        );

        self::assertSame($bare, $one);
    }

    public function testContinueTwoSkipsToTheNextOuterIteration(): void
    {
        $out = self::render(
            '{% for a in 1..2 %}'
            . '{% switch 1 %}{% case 1 %}{% continue 2 %}{% default %}{% endswitch %}'
            . 'unreachable'
            . '{% endfor %}'
        );

        // `continue 2` leaves the switch and skips the rest of the loop's
        // iteration, so neither the tail nor `unreachable` is printed.
        self::assertSame('', $out);
    }

    /**
     * A `{% for … if %}` body is wrapped in an extra `if (…):`, which PHP does not
     * number. Counting it would make every level off by one.
     */
    public function testTheFilterIfDoesNotCountAsALevel(): void
    {
        $out = self::render(
            '{% for a in 1..2 if a > 0 %}{% for b in 1..3 %}'
            . '{% switch b %}{% case 2 %}{% break 3 %}{% default %}{{ a }}{{ b }};{% endswitch %}'
            . '{% endfor %}{% endfor %}'
        );

        self::assertSame('11;', $out);
    }

    public function testALevelIsRefusedWhenItReachesPastTheOpenConstructs(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% break 5 %}' reaches past the 1 enclosing loop or switch");

        self::render('{% for a in 1..2 %}{% break 5 %}{% endfor %}');
    }

    public function testALevelMustBeAnIntegerLiteral(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% break 1+1 %}' needs a positive integer level");

        self::render('{% for a in 1..2 %}{% break 1+1 %}{% endfor %}');
    }

    public function testALevelMustBePositive(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% break 0 %}' is not a valid level");

        self::render('{% for a in 1..2 %}{% break 0 %}{% endfor %}');
    }

    public function testALevelCannotBeAFloat(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage('needs a positive integer level');

        self::render('{% for a in 1..2 %}{% break 2.0 %}{% endfor %}');
    }

    public function testALevelCannotBeAVariable(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage('needs a positive integer level');

        self::render('{% for a in 1..2 %}{% break n %}{% endfor %}');
    }

    /**
     * `{% else %}` closes the PHP loop, so a level must not count it either.
     */
    public function testALoopElseBranchDoesNotCountAsALevel(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% break 2 %}' reaches past the 1 enclosing loop or switch");

        self::render('{% for a in [] %}{% break 2 %}{% else %}x{% endfor %}');
    }

    /**
     * PHP compiles `continue` targeting a `switch` into a `break` and warns. The
     * engine refuses it instead of emitting code that does the wrong thing.
     */
    public function testContinueTargetingASwitchIsRefused(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage(
            "'{% continue 1 %}' targets a '{% switch %}' — PHP treats that as 'break', not 'continue'."
        );

        self::render(
            '{% for a in 1..2 %}{% switch 1 %}{% case 1 %}{% continue 1 %}{% default %}{% endswitch %}{% endfor %}'
        );
    }

    public function testTheLevelErrorNamesTheTemplateAndLine(): void
    {
        try {
            self::render("line1\n{% for a in 1..2 %}\n{% break 9 %}{% endfor %}");
            self::fail('expected a level error');
        } catch (ClarityException $e) {
            self::assertSame('t', $e->templateName);
            self::assertSame(3, $e->templateLine);
        }
    }

    /**
     * A failed compile must not leave construct state behind: the engine reuses
     * one Compiler, so a leftover switch would make the NEXT template's levels
     * look deeper than they are.
     */
    public function testAFailedCompileDoesNotPoisonTheNextOne(): void
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_loop_poison_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader([
            'bad'  => '{% for a in 1..2 %}{% switch 1 %}{% case 1 %}{% break 9 %}{% default %}{% endswitch %}{% endfor %}',
            'good' => '{% for a in 1..2 %}{{ a }}{% endfor %}',
        ]));

        try {
            $engine->render('bad');
            self::fail('expected the first template to fail');
        } catch (ClarityException) {
            // expected
        }

        self::assertSame('12', $engine->render('good'));
    }
}

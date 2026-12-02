<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * `{% switch %}` / `{% case %}` / `{% default %}` / `{% endswitch %}`.
 *
 * Two deliberate divergences from Volt, both in Clarity's favour:
 *
 *  - Nested switches are allowed. Volt throws "A nested switch detected. There is
 *    no nested switch-case statements support"; PHP supports it.
 *  - Output before the first label is a template error with a line number. Volt
 *    emits the text and lets PHP fail with
 *    `syntax error, unexpected T_INLINE_HTML, expecting "endswitch" or "case"`.
 *
 * Fall-through follows PHP: without `{% break %}` execution continues into the
 * next case. That is the language semantics, so it is documented rather than
 * "fixed".
 */
final class SwitchTest extends TestCase
{
    private static int $seq = 0;

    /**
     * @param array<string,mixed> $vars
     */
    private static function render(string $template, array $vars = []): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_switch_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader(['t' => $template]));

        return $engine->render('t', $vars);
    }

    public function testMatchingCaseIsRendered(): void
    {
        $out = self::render(
            '{% switch n %}{% case 1 %}one{% break %}{% case 2 %}two{% break %}{% default %}other{% break %}{% endswitch %}',
            ['n' => 2]
        );

        self::assertSame('two', $out);
    }

    public function testDefaultIsRenderedWhenNothingMatches(): void
    {
        $out = self::render(
            '{% switch n %}{% case 1 %}one{% break %}{% default %}other{% break %}{% endswitch %}',
            ['n' => 9]
        );

        self::assertSame('other', $out);
    }

    public function testNoDefaultAndNoMatchRendersNothing(): void
    {
        self::assertSame('', self::render('{% switch n %}{% case 1 %}one{% break %}{% endswitch %}', ['n' => 9]));
    }

    public function testCaseLabelIsAnExpression(): void
    {
        $out = self::render('{% switch n %}{% case 1 + 1 %}two{% break %}{% endswitch %}', ['n' => 2]);

        self::assertSame('two', $out);
    }

    public function testFallThroughFollowsPhpSemantics(): void
    {
        // No `{% break %}` after the matching case: PHP falls through.
        $out = self::render('{% switch n %}{% case 1 %}a{% case 2 %}b{% endswitch %}', ['n' => 1]);

        self::assertSame('ab', $out);
    }

    public function testEmptyBodyIsAllowed(): void
    {
        self::assertSame('', self::render('{% switch n %}{% case 1 %}{% endswitch %}', ['n' => 1]));
    }

    public function testWhitespaceBeforeTheFirstCaseIsDropped(): void
    {
        $out = self::render("{% switch n %}\n   {% case 1 %}one{% break %}{% endswitch %}", ['n' => 1]);

        self::assertSame('one', $out);
    }

    public function testTextBeforeTheFirstCaseIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("Output is not allowed between '{% switch %}' and the first");

        self::render('{% switch n %}TEXT{% case 1 %}one{% endswitch %}', ['n' => 1]);
    }

    public function testSwitchWithoutLabelsIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("needs at least one '{% case %}' or '{% default %}'");

        self::render('{% switch n %}{% endswitch %}', ['n' => 1]);
    }

    public function testStrayCaseIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% case %}' without a matching '{% switch %}'");

        self::render('{% case 1 %}');
    }

    public function testStrayEndswitchIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% endswitch %}' without a matching '{% switch %}'");

        self::render('{% endswitch %}');
    }

    public function testNestedSwitchIsAllowed(): void
    {
        // Divergence from Volt, which refuses this outright.
        $out = self::render(
            '{% switch a %}{% case 1 %}{% switch b %}{% case 2 %}X{% break %}{% endswitch %}{% break %}{% endswitch %}',
            ['a' => 1, 'b' => 2]
        );

        self::assertSame('X', $out);
    }

    public function testBreakInsideSwitchIsAllowed(): void
    {
        $out = self::render('{% switch n %}{% case 1 %}a{% break %}{% default %}d{% endswitch %}', ['n' => 1]);

        self::assertSame('a', $out);
    }

    public function testContinueInsideSwitchIsRejected(): void
    {
        // PHP treats `continue` in a switch as `break` and warns; refusing it keeps
        // the intent explicit.
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("only valid inside a '{% for %}' loop");

        self::render('{% switch n %}{% case 1 %}{% continue %}{% endswitch %}', ['n' => 1]);
    }

    public function testSwitchInsideALoopWorks(): void
    {
        $out = self::render(
            '{% for i in 1..3 %}{% switch i %}{% case 2 %}two{% break %}{% default %}{{ i }}{% break %}{% endswitch %}{% endfor %}'
        );

        self::assertSame('1two3', $out);
    }

    public function testSwitchDoesNotLeakIntoTheFollowingLoopGuard(): void
    {
        // A `break` after the switch closes must still require a loop.
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("only valid inside a '{% for %}' loop");

        self::render('{% switch n %}{% case 1 %}a{% break %}{% endswitch %}{% break %}', ['n' => 1]);
    }
}

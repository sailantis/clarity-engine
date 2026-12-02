<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityEngine;
use Clarity\Engine\Policy;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * `{% autoescape true|false %}…{% endautoescape %}`.
 *
 * This controls the AUTOMATIC wrapper only. Three things deliberately keep their
 * own meaning, and the tests pin all three:
 *
 *  - `|> raw` still emits verbatim (the author being explicit about a value);
 *  - `|> escape` still escapes;
 *  - denying the `escapeHtml` policy rule still means no automatic escaping
 *    anywhere, whatever the template writes.
 */
final class AutoEscapeTest extends TestCase
{
    private static int $seq = 0;

    /**
     * @param array<string,mixed> $vars
     */
    private static function render(string $template, array $vars = [], ?Policy $policy = null): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_autoescape_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader(['t' => $template]));
        if ($policy !== null) {
            $engine->setPolicy($policy);
        }

        return $engine->render('t', $vars);
    }

    public function testOutputIsEscapedByDefault(): void
    {
        self::assertSame('&lt;b&gt;', self::render('{{ h }}', ['h' => '<b>']));
    }

    public function testFalseDisablesEscapingForTheBlock(): void
    {
        self::assertSame('<b>', self::render('{% autoescape false %}{{ h }}{% endautoescape %}', ['h' => '<b>']));
    }

    public function testTrueIsTheDefault(): void
    {
        self::assertSame('&lt;b&gt;', self::render('{% autoescape true %}{{ h }}{% endautoescape %}', ['h' => '<b>']));
    }

    public function testNestedBlocksRestoreTheOuterDecision(): void
    {
        $out = self::render(
            '{% autoescape false %}[{{ h }}]{% autoescape true %}({{ h }}){% endautoescape %}[{{ h }}]{% endautoescape %}',
            ['h' => '<b>']
        );

        self::assertSame('[<b>](&lt;b&gt;)[<b>]', $out);
    }

    public function testTheDecisionEndsAtTheClosingTag(): void
    {
        $out = self::render('{% autoescape false %}{{ h }}{% endautoescape %}{{ h }}', ['h' => '<b>']);

        self::assertSame('<b>&lt;b&gt;', $out);
    }

    public function testRawStillWinsInsideAFalseBlock(): void
    {
        $out = self::render('{% autoescape false %}{{ h |> raw }}{% endautoescape %}', ['h' => '<b>']);

        self::assertSame('<b>', $out);
    }

    public function testEscapeStillWorksInsideAFalseBlock(): void
    {
        $out = self::render('{% autoescape false %}{{ h |> escape }}{% endautoescape %}', ['h' => '<b>']);

        self::assertSame('&lt;b&gt;', $out);
    }

    public function testTrueBlockEscapesEvenWhenTheDefaultWasDisabledByAParent(): void
    {
        $out = self::render(
            '{% autoescape false %}{% autoescape true %}{{ h }}{% endautoescape %}{% endautoescape %}',
            ['h' => '<b>']
        );

        self::assertSame('&lt;b&gt;', $out);
    }

    public function testThePolicyStillWinsWhenEscapeHtmlIsDenied(): void
    {
        // A template cannot opt itself into escaping the policy forbids.
        $out = self::render(
            '{% autoescape true %}{{ h }}{% endautoescape %}',
            ['h' => '<b>'],
            Policy::restricted()->denyRule('escapeHtml')
        );

        self::assertSame('<b>', $out);
    }

    public function testUnclosedBlockIsRejected(): void
    {
        $this->expectException(\Clarity\ClarityException::class);
        $this->expectExceptionMessage("Unclosed '{% autoescape %}' tag");

        self::render('{% autoescape false %}{{ h }}', ['h' => '<b>']);
    }

    public function testStrayEndAutoescapeIsRejected(): void
    {
        $this->expectException(\Clarity\ClarityException::class);
        $this->expectExceptionMessage("'{% endautoescape %}' without a matching");

        self::render('{% endautoescape %}');
    }

    public function testArgumentMustBeTrueOrFalse(): void
    {
        $this->expectException(\Clarity\ClarityException::class);
        $this->expectExceptionMessage("needs 'true' or 'false'");

        self::render('{% autoescape maybe %}x{% endautoescape %}');
    }

    public function testBlockWorksInsideALoop(): void
    {
        $out = self::render(
            '{% for i in 1..2 %}{% autoescape false %}{{ h }}{% endautoescape %}{% endfor %}',
            ['h' => '<b>']
        );

        self::assertSame('<b><b>', $out);
    }
}

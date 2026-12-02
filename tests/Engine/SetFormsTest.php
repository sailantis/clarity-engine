<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * `{% set %}` with several assignments and with compound operators.
 *
 * The splitter is bracket- and string-aware, so a comma inside a call, a literal
 * or a string never separates assignments. The operator is matched explicitly and
 * longest-first, so `a += b` is not read as `a +` followed by `= b`.
 */
final class SetFormsTest extends TestCase
{
    private static int $seq = 0;

    /**
     * @param array<string,mixed> $vars
     */
    private static function render(string $template, array $vars = []): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_set_forms_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader(['t' => $template]));

        return $engine->render('t', $vars);
    }

    public function testSingleAssignmentStillWorks(): void
    {
        self::assertSame('1', self::render('{% set a = 1 %}{{ a }}'));
    }

    public function testMultipleAssignments(): void
    {
        self::assertSame('12', self::render('{% set a = 1, b = 2 %}{{ a }}{{ b }}'));
    }

    public function testCommaInsideAStringDoesNotSplit(): void
    {
        self::assertSame('x,y|1', self::render('{% set s = "x,y", n = 1 %}{{ s }}|{{ n }}'));
    }

    public function testCommaInsideALiteralDoesNotSplit(): void
    {
        self::assertSame('12', self::render('{% set m = {a: 1, b: 2} %}{{ m:a }}{{ m:b }}'));
    }

    public function testCommaInsideACallDoesNotSplit(): void
    {
        // `sprintf` is a registered filter/inline function, so it is allowed in the
        // sandbox where a bare PHP function would not be.
        $out = self::render('{% set a = sprintf("%s-%s", "x", "y"), b = 2 %}{{ a }}|{{ b }}');

        self::assertSame('x-y|2', $out);
    }

    public function testCompoundAdd(): void
    {
        self::assertSame('3', self::render('{% set n = 1 %}{% set n += 2 %}{{ n }}'));
    }

    public function testCompoundSubtract(): void
    {
        self::assertSame('3', self::render('{% set n = 5 %}{% set n -= 2 %}{{ n }}'));
    }

    public function testCompoundMultiply(): void
    {
        self::assertSame('6', self::render('{% set n = 3 %}{% set n *= 2 %}{{ n }}'));
    }

    public function testCompoundDivide(): void
    {
        self::assertSame('4', self::render('{% set n = 8 %}{% set n /= 2 %}{{ n }}'));
    }

    public function testCompoundOperatorsInsideAList(): void
    {
        self::assertSame('29', self::render('{% set a = 1, b = 10 %}{% set a += 1, b -= 1 %}{{ a }}{{ b }}'));
    }

    public function testCompoundOnAStringIsAPhpTypeError(): void
    {
        // `+=` is PHP's `+=`, so it is numeric addition. Concatenation is `~`.
        $this->expectException(ClarityException::class);

        self::render('{% set s = "a" %}{% set s += "b" %}{{ s }}');
    }

    public function testChainTargetIsStillSupported(): void
    {
        self::assertSame('2', self::render('{% set m = {a: 1} %}{% set m:a = 2 %}{{ m:a }}'));
    }

    public function testReservedTargetIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("Variable 'this' cannot be assigned to");

        self::render('{% set this = 1 %}');
    }

    public function testMissingOperatorIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage('Malformed set directive');

        self::render('{% set a %}');
    }

    public function testLaterAssignmentSeesTheEarlierOne(): void
    {
        // The assignments are sequential PHP statements, so `b` reads `a` AFTER the
        // update: a = 1, then b = 1 + 1.
        self::assertSame('2', self::render('{% set a = 1, b = a + 1 %}{{ b }}'));
        self::assertSame('2', self::render('{% set a = 1, b = a + 1 %}{{ b }}', ['a' => 99]));
    }

    public function testCompilingOrderWithinOneTagIsLeftToRight(): void
    {
        // Both assignments are emitted in source order.
        self::assertSame('12', self::render('{% set a = 1, b = 2 %}{{ a }}{{ b }}'));
    }
}

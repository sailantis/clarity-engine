<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * Template nesting is bounded, and the failure is a template diagnostic.
 *
 * The compiler is recursive, so without a limit a hostile or generated template
 * exhausts memory and the error is `memory exhausted` from inside the compiler.
 * Volt bounds this as well, at 99 Lemon stack entries.
 *
 * The limit is 128, which is far above any real template (the deepest in this
 * project is 4) and far below the point where memory matters.
 */
final class NestingDepthTest extends TestCase
{
    private static int $seq = 0;

    private const LIMIT = 128;

    private static function render(string $template): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_depth_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader(['t' => $template]));

        return $engine->render('t');
    }

    private static function nestedIfs(int $depth): string
    {
        return \str_repeat('{% if true %}', $depth)
            . 'x'
            . \str_repeat('{% endif %}', $depth);
    }

    public function testShallowNestingCompiles(): void
    {
        self::assertSame('x', self::render(self::nestedIfs(4)));
    }

    public function testReasonableNestingCompiles(): void
    {
        // Well beyond anything hand-written, and still fine.
        self::assertSame('x', self::render(self::nestedIfs(100)));
    }

    public function testTheLimitItselfCompiles(): void
    {
        self::assertSame('x', self::render(self::nestedIfs(self::LIMIT - 1)));
    }

    public function testTooDeepNestingIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage('Template nesting is too deep');

        self::render(self::nestedIfs(self::LIMIT + 2));
    }

    public function testTheFailureIsATemplateDiagnosticNotMemoryExhaustion(): void
    {
        // The whole point: a located ClarityException instead of a PHP fatal.
        try {
            self::render(self::nestedIfs(300));
            self::fail('expected a nesting error');
        } catch (ClarityException $e) {
            self::assertStringContainsString('too deep', $e->getMessage());
            self::assertSame('t', $e->templateName);
        }
    }

    public function testLoopsCountTowardsTheLimitToo(): void
    {
        $template = \str_repeat('{% for i in [1] %}', self::LIMIT + 2)
            . 'x'
            . \str_repeat('{% endfor %}', self::LIMIT + 2);

        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage('Template nesting is too deep');

        self::render($template);
    }

    public function testMixedConstructsCount(): void
    {
        $template = \str_repeat('{% if true %}{% for i in [1] %}', 70)
            . 'x'
            . \str_repeat('{% endfor %}{% endif %}', 70);

        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage('Template nesting is too deep');

        self::render($template);
    }
}

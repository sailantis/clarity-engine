<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * The `is <type>` test family.
 *
 * Volt has `numeric` and `scalar`; Twig has the wider set. Before this Clarity had
 * only `even` and `odd`, so `{{ x is numeric }}` failed with "Unknown test".
 *
 * Each test is one PHP predicate. `iterable` deliberately keeps its own meaning
 * (`is_array() || Traversable`) rather than `is_iterable()`, which is a documented
 * choice rather than an accident.
 */
final class TypeTestTest extends TestCase
{
    private static int $seq = 0;

    /**
     * @param array<string,mixed> $vars
     */
    private static function render(string $template, array $vars = []): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_type_tests_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader(['t' => $template]));

        return $engine->render('t', $vars);
    }

    /**
     * `1` for true and '' for false, which is how a boolean renders.
     *
     * @param array<string,mixed> $vars
     */
    private static function truth(string $expression, array $vars = []): bool
    {
        return self::render('{{ ' . $expression . ' }}', $vars) === '1';
    }

    public function testNumeric(): void
    {
        self::assertTrue(self::truth('x is numeric', ['x' => '12']));
        self::assertTrue(self::truth('x is numeric', ['x' => 12]));
        self::assertFalse(self::truth('x is numeric', ['x' => 'abc']));
    }

    public function testScalar(): void
    {
        self::assertTrue(self::truth('x is scalar', ['x' => 1]));
        self::assertTrue(self::truth('x is scalar', ['x' => 'a']));
        self::assertFalse(self::truth('x is scalar', ['x' => [1]]));
    }

    public function testString(): void
    {
        self::assertTrue(self::truth('x is string', ['x' => 'a']));
        self::assertFalse(self::truth('x is string', ['x' => 1]));
    }

    public function testInteger(): void
    {
        self::assertTrue(self::truth('x is integer', ['x' => 1]));
        self::assertFalse(self::truth('x is integer', ['x' => 1.0]));
    }

    public function testFloat(): void
    {
        self::assertTrue(self::truth('x is float', ['x' => 1.5]));
        self::assertFalse(self::truth('x is float', ['x' => 1]));
    }

    public function testBoolean(): void
    {
        self::assertTrue(self::truth('x is boolean', ['x' => true]));
        self::assertFalse(self::truth('x is boolean', ['x' => 0]));
    }

    public function testArray(): void
    {
        self::assertTrue(self::truth('x is array', ['x' => [1]]));
        self::assertFalse(self::truth('x is array', ['x' => 'a']));
    }

    public function testObject(): void
    {
        self::assertTrue(self::truth('x is object', ['x' => (object) ['a' => 1]]));
        self::assertFalse(self::truth('x is object', ['x' => [1]]));
    }

    public function testCallable(): void
    {
        self::assertTrue(self::truth('x is callable', ['x' => 'strlen']));
        self::assertFalse(self::truth('x is callable', ['x' => 'not_a_function_xyz']));
    }

    public function testIterableKeepsItsOwnMeaning(): void
    {
        // array-or-Traversable, as documented, NOT is_iterable().
        self::assertTrue(self::truth('x is iterable', ['x' => [1]]));
        self::assertFalse(self::truth('x is iterable', ['x' => 1]));
    }

    public function testNegatedFormWorks(): void
    {
        self::assertTrue(self::truth('x is not numeric', ['x' => 'abc']));
        self::assertFalse(self::truth('x is not numeric', ['x' => '12']));
    }

    public function testUnknownTestStillReportsTheSupportedList(): void
    {
        $this->expectException(\Clarity\ClarityException::class);
        $this->expectExceptionMessage("Unknown test 'wobble'");

        self::render('{{ 1 is wobble }}');
    }

    public function testTypeTestsWorkInACondition(): void
    {
        self::assertSame(
            'yes',
            self::render('{% if x is numeric %}yes{% else %}no{% endif %}', ['x' => '42'])
        );
    }
}

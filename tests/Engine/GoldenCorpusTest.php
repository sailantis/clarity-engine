<?php
namespace Clarity\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Pins the complete observable behaviour of the compiler, one corpus entry per
 * golden file.
 *
 * A failure here is not automatically a bug: it means the emitted code, the
 * output, or an error message changed. Read the diff. When the change is the one
 * you intended, regenerate with:
 *
 *   php tests/generate-golden.php            # rewrite every golden
 *   php tests/generate-golden.php <name>     # rewrite one
 *
 * Goldens are committed, so a behaviour change is always visible in review.
 */
final class GoldenCorpusTest extends TestCase
{
    private const EXPECTED_DIR = __DIR__ . '/../fixtures/golden/expected';

    /**
     * @dataProvider corpus
     */
    public function testCorpusEntryMatchesGolden(string $name): void
    {
        $actual  = GoldenCorpusRunner::run(GoldenCorpus::all()[$name]);
        $expected = self::readGolden($name);

        self::assertNotNull(
            $expected,
            "No golden recorded for '{$name}'. Run: php tests/generate-golden.php"
        );

        // Compare field by field so a failure says WHICH observable changed
        // rather than dumping two multi-kilobyte strings.
        self::assertSame($expected['error'], $actual['error'], "'{$name}': the compile/render error record changed.");
        self::assertSame($expected['output'], $actual['output'], "'{$name}': the rendered output changed.");
        self::assertSame($expected['code'], $actual['code'], "'{$name}': the emitted class code changed.");
    }

    /** @return iterable<string, array{0:string}> */
    public function corpus(): iterable
    {
        foreach (\array_keys(GoldenCorpus::all()) as $name) {
            yield $name => [$name];
        }
    }

    public static function goldenPath(string $name): string
    {
        return self::EXPECTED_DIR . '/' . $name . '.json';
    }

    /**
     * @return array{code: ?string, output: ?string, error: ?array}|null
     */
    public static function readGolden(string $name): ?array
    {
        $path = self::goldenPath($name);
        if (!\is_file($path)) {
            return null;
        }

        /** @var array{code: ?string, output: ?string, error: ?array}|null $decoded */
        $decoded = \json_decode((string) \file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @param array{code: ?string, output: ?string, error: ?array} $record
     */
    public static function writeGolden(string $name, array $record): void
    {
        if (!\is_dir(self::EXPECTED_DIR)) {
            \mkdir(self::EXPECTED_DIR, 0755, true);
        }

        \file_put_contents(
            self::goldenPath($name),
            \json_encode($record, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n"
        );
    }
}

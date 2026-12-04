<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\Engine\Compiler;
use Clarity\Engine\Policy;
use Clarity\Engine\Registry;
use Clarity\Template\ArrayLoader;

/**
 * Compiles and renders one {@see GoldenCorpus} entry into a comparable record.
 *
 * The record is what a golden file stores and what the test asserts. It is
 * deliberately *observable behaviour only*: emitted code, rendered output, and —
 * for the error entries — the exception's class, message and template line.
 * Nothing about the compiler's internals, so a refactor that preserves behaviour
 * produces an identical record.
 *
 * @internal
 */
final class GoldenCorpusRunner
{
    /**
     * Produce the record for one corpus entry.
     *
     * @param array{templates: array<string,string>, render?: string, vars?: array<string,mixed>, policy?: string, errors?: bool} $definition
     * @return array{code: ?string, output: ?string, error: ?array{class: string, message: string, templateName: string, templateLine: int}}
     */
    public static function run(array $definition): array
    {
        $templates = $definition['templates'];
        $render    = $definition['render'] ?? \array_key_first($templates);
        $vars      = $definition['vars'] ?? [];
        $record    = ['code' => null, 'output' => null, 'error' => null];

        // Compile alone first: it is the half that the pre-scan refactor touches,
        // and an error entry must record the COMPILE error even when rendering
        // would also have failed.
        try {
            $compiled = self::compiler($definition)->compile($render, new ArrayLoader($templates));
            $record['code'] = self::normalize($compiled->code);
        } catch (\Throwable $e) {
            $record['error'] = self::describe($e);

            return $record;
        }

        try {
            $record['output'] = self::render($templates, $render, $vars, $definition['policy'] ?? null);
        } catch (\Throwable $e) {
            $record['error'] = self::describe($e);
        }

        return $record;
    }

    /**
     * Render through the engine, which is what adds runtime error mapping.
     *
     * @param array<string,string> $templates
     * @param array<string,mixed>  $vars
     */
    private static function render(array $templates, string $render, array $vars, ?string $policy): string
    {
        $engine = new \Clarity\ClarityEngine();
        $engine->setCachePath(self::cacheDir());
        $engine->setLoader(new ArrayLoader($templates));
        $engine->setPolicy(self::policy($policy));

        return $engine->render($render, $vars);
    }

    private static function compiler(array $definition): Compiler
    {
        return (new Compiler())
            ->setRegistry(new Registry())
            ->setPolicy(self::policy($definition['policy'] ?? null));
    }

    /**
     * A named policy preset. Named rather than inline so a corpus entry stays
     * declarative and the preset can be changed in one place.
     */
    private static function policy(?string $name): Policy
    {
        return match ($name) {
            'unrestricted' => Policy::unrestricted(),
            'no-escape'    => Policy::default()->denyRule('escapeHtml'),
            default        => Policy::default(),
        };
    }

    private static function cacheDir(): string
    {
        $dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_golden_corpus';
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0755, true);
        }

        return $dir;
    }

    /**
     * @return array{class: string, message: string, templateName: string, templateLine: int}
     */
    private static function describe(\Throwable $e): array
    {
        return [
            'class'        => \get_class($e),
            'message'      => $e->getMessage(),
            'templateName' => $e instanceof ClarityException ? $e->templateName : '',
            'templateLine' => $e instanceof ClarityException ? $e->templateLine : 0,
        ];
    }

    /**
     * Strip the machine-dependent parts.
     *
     * Three things vary per run, per checkout, or per deliberate version bump and
     * would make a golden useless:
     *  - the class name embeds a template hash and a digest of the emitted source;
     *  - the policy digest is a hash of the policy object;
     *  - `$compilerVersion` is bumped on purpose, and leaving it in would make
     *    every golden stale on each bump.
     * Everything else — including the line numbers in the source map — is left
     * alone, because it IS behaviour.
     */
    public static function normalize(string $code): string
    {
        $code = (string) \preg_replace(
            '/__Clarity_[0-9a-f]{16}_[0-9a-f]+/',
            '__Clarity_TPL_DIGEST',
            $code
        );

        $code = (string) \preg_replace(
            "/(\\\$policyDigest = )'[0-9a-f]+'/",
            "$1'POLICY_DIGEST'",
            $code
        );

        // The compiler version is bumped deliberately, and it is not emitted
        // behaviour — leaving it in would make every golden stale on each bump.
        return (string) \preg_replace(
            '/(\$compilerVersion = )\d+/',
            '${1}0',
            $code
        );
    }
}

<?php
namespace Clarity\Engine;

use Clarity\ClarityException;
use Clarity\Template\TemplateLoader;
use ParseError;

/**
 * Compiles templates ahead of the first request, so deploy-time work is not
 * request-time work.
 *
 * A cold request pays engine boot, compilation and a cache write. Doing it for
 * every template during deployment moves that cost out of the request path
 * entirely — the first request after a release then finds a warm cache and pays
 * only the freshness check.
 *
 * Enumeration comes from the loader ({@see TemplateLoader::listTemplates()}),
 * not from a hand-written list, so a partial that is only ever `{% include %}`d is
 * warmed too: it is inlined into its parent and nothing else would name it.
 *
 * Failures are per template. One broken template is reported and the run
 * continues, because a deploy script wants the complete list of what is wrong,
 * not just the first thing. Nothing is ever deleted: an existing cache file
 * survives a failed compile, so a deploy that fails can be rolled back simply by
 * not promoting it.
 *
 * This compiles only; it never renders. A template that needs variables to render
 * still compiles fine, which is what makes warming a whole view directory
 * possible without inventing data for each one.
 */
final class TemplateWarmer
{
    public function __construct(
        private readonly Compiler $compiler,
        private readonly Cache $cache,
        private readonly TemplateLoader $loader,
    ) {
    }

    /**
     * Compile every named template, or every template the loader enumerates.
     *
     * @param iterable<string>|null $names Template names, or null to use
     *                                    {@see TemplateLoader::listTemplates()}.
     * @return WarmupResult
     */
    public function warm(?iterable $names = null): WarmupResult
    {
        $written   = [];
        $unchanged = [];
        $failed    = [];

        foreach ($names ?? $this->loader->listTemplates() as $name) {
            try {
                $compiled = $this->compiler->compile($name, $this->loader);

                // Validate before writing: a template whose generated PHP does not
                // parse would make the cache file unloadable at render time. Failing
                // here turns that into a deploy error naming the template line.
                self::assertValidPhp($compiled->code, $name);

                if ($this->cache->write($name, $compiled)) {
                    $written[$name] = \strlen($compiled->code);
                } else {
                    $unchanged[$name] = \strlen($compiled->code);
                }
            } catch (\Throwable $e) {
                $failed[$name] = $e;
            }
        }

        return new WarmupResult($written, $unchanged, $failed);
    }

    /**
     * Refuse generated PHP that cannot be parsed.
     *
     * `token_get_all()` with `TOKEN_PARSE` runs the real parser, so anything PHP
     * would reject at include time is rejected here, without the class being
     * declared. That is the whole reason it is used instead of `require`: warming
     * a thousand templates must not load a thousand classes.
     *
     * The `ParseError` is rethrown as a {@see ClarityException} naming the
     * template, so a compile failure and a syntax failure look the same to the
     * caller. The generated-code line cannot be mapped back to a template line
     * without the source map, so the message carries the file line only.
     *
     * @throws ClarityException
     */
    private static function assertValidPhp(string $code, string $templateName): void
    {
        try {
            \token_get_all("<?php\n" . $code, \TOKEN_PARSE);
        } catch (ParseError $e) {
            throw new ClarityException(
                'Generated PHP for template could not be parsed: '
                    . $e->getMessage() . ' (generated line ' . $e->getLine() . ')',
                $templateName,
                previous: $e,
            );
        }
    }
}

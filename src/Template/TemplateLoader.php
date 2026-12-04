<?php
namespace Clarity\Template;

/**
 * Abstraction over template sources.
 *
 * A loader translates a logical template name (e.g. 'home', 'admin::dashboard',
 * 'layouts/base') into a {@see TemplateSource} containing the revision metadata
 * and, lazily, the raw source code.
 *
 * Implementations:
 *  - {@see FileLoader}         — reads from the filesystem (default)
 *  - {@see ArrayLoader}        — serves templates from an in-memory array
 *  - {@see StringLoader}       — wraps a single hardcoded template string
 *  - {@see CompositeLoader}    — tries several loaders in order
 *  - {@see DomainRouterLoader} — routes `domain::name` to a per-domain loader
 *
 * Custom loaders can read from databases, remote APIs, PHAR archives, and similar sources.
 */
interface TemplateLoader
{
    /**
     * Load a template by its logical name and return its source with revision metadata.
     *
     * The revision ({@see TemplateSource::$revision}) must be cheap to obtain, for example
     * a filemtime() call for file-based loaders. The source is fetched lazily through
     * {@see TemplateSource::getCode()}, and only when the engine needs to compile.
     *
     * @param string $name Logical template name, e.g. 'home', 'admin::dashboard',
     *                     'layouts/base'. Must not be empty.
     * @return TemplateSource|null The template source, or null if this loader does not provide the template.
     * @throws \RuntimeException If the name is invalid for this loader or the lookup fails, e.g. for an unknown domain.
     */
    public function load(string $name): ?TemplateSource;

    /**
     * Return the loaders wrapped by this loader.
     *
     * The engine uses this to traverse loader hierarchies, for example to apply setExtension()
     * to every FileLoader beneath a DomainRouterLoader.
     *
     * @return TemplateLoader[] The wrapped loaders, or an empty array for a leaf loader.
     */
    public function getSubLoaders(): array;

    /**
     * Every template name this loader can serve, as `load()` would accept it.
     *
     * This exists for build-time warmup: compiling every template ahead of the first
     * request moves that cost out of the request path. It is the only way to reach
     * templates that are never rendered directly — a partial that is only ever
     * `{% include %}`d is inlined into its parent, so nothing else would name it.
     *
     * Enumeration may do I/O (a directory walk), unlike the rest of the interface,
     * because it runs at deploy time rather than per request.
     *
     * Names must round-trip: for every name yielded where the template exists,
     * `load($name)` must return it. Implementations may therefore skip files whose
     * names `load()` would reject.
     *
     * @return iterable<string> Logical template names. May be lazy.
     */
    public function listTemplates(): iterable;
}

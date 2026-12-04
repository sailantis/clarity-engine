<?php
namespace Clarity\Template;

use Clarity\ClarityException;

/**
 * Filesystem-backed template loader.
 *
 * Converts logical template names to file paths under the configured base path.
 * Dots, slashes, and backslashes are interchangeable as directory separators. A name
 * cannot resolve outside the base path by its spelling (symbolic links inside the base
 * are not checked):
 *
 *   'home'               → {basePath}/home{ext}
 *   'layouts/base'       → {basePath}/layouts/base{ext}
 *   'layouts.base'       → {basePath}/layouts/base{ext}   (same thing)
 *   'admin.user.profile' → {basePath}/admin/user/profile{ext}
 *
 * Names are validated, not merely sanitized, because a name can come from outside
 * the application (for example a request parameter). Names that would resolve outside
 * the base path are rejected with a ClarityException, in two forms:
 *
 *   - **Absolute paths** (leading `/`, a Windows drive, or a UNC share). A template
 *     name locates a template; it is not a file read.
 *   - **Parent references** (any name containing `..`, e.g. `../secret` or `a/../../b`).
 *     Templates are addressed downward from the base path. To read another tree,
 *     register it as a namespace with `addNamespace()`.
 *
 * Empty segments (such as `a//b`) and control characters are also rejected.
 *
 * `load()` calls filemtime() eagerly, a cheap metadata lookup, and defers
 * file_get_contents() until getCode(). When the compiled cache is fresh, getCode()
 * is never called, so no template content is read.
 */

final class FileLoader implements TemplateLoader
{
    public const DEFAULT_EXTENSION = '.clarity.html';

    private string $basePath;

    private string $extension;

    /** @var array<string,string> logical name → resolved path */
    private array $resolvedNameCache = [];

    /**
     * @param string  $basePath  Base directory for template resolution.
     * @param ?string $extension File extension with or without leading dot.
     */
    public function __construct(
        string $basePath,
        ?string $extension = null,
    ) {
        $this->basePath = rtrim($basePath, '/\\');
        if ($extension === null) {
            $extension = self::DEFAULT_EXTENSION;
        } elseif ($extension !== '' && $extension[0] !== '.') {
            $extension = '.' . $extension;
        }
        $this->extension = $extension;
    }

    /**
     * Set the view file extension for this instance.
     *
     * @param string $extension Extension with or without a leading dot. An empty
     *                          string disables extension appending.
     * @return $this
     */
    public function setExtension(string $extension): static
    {
        if ($extension !== '' && $extension[0] !== '.') {
            $extension = '.' . $extension;
        }
        $this->extension = $extension;
        // A changed extension changes every resolved path, so drop the cache.
        $this->resolvedNameCache = [];
        return $this;
    }

    /**
     * Get the effective file extension used when resolving templates.
     *
     * @return string Extension including leading dot or empty string.
     */
    public function getExtension(): string
    {
        return $this->extension;
    }

    /**
     * Set the base path for resolving relative template names.
     *
     * @param string $path Base directory for templates.
     * @return $this
     */
    public function setBasePath(string $path): static
    {
        $this->basePath          = rtrim($path, '/\\');
        $this->resolvedNameCache = [];
        return $this;
    }

    /**
     * Get the currently configured base path for template resolution.
     *
     * @return string Base directory for templates.
     */
    public function getBasePath(): string
    {
        return $this->basePath;
    }

    /**
     * @inheritDoc
     */
    public function load(string $name): ?TemplateSource
    {
        $path = $this->resolveName($name);

        // PHP caches file metadata and realpaths per process. Long-lived workers
        // may otherwise use a stale mtime after a file changes or a deploy swaps
        // a symlink. Clear both caches so the revision reflects the current file.
        \clearstatcache(true, $path);

        $mtime = @\filemtime($path);

        if ($mtime === false) {
            return null;
        }

        return new TemplateSource(
            revision: $mtime,
            codeLoader: static function () use ($path, $name): string {
                $code = @file_get_contents($path);
                if ($code === false) {
                    throw new \RuntimeException("Failed to read template: {$name} ({$path})");
                }
                return $code;
            },
            path: $path,
        );
    }

    /**
     * Resolve a logical template name to a path under the base path.
     *
     * Public for diagnostic use.
     *
     * @throws ClarityException When the name is absolute, has an empty segment (including
     *                          one produced by a `..` reference), or contains a control character.
     */
    public function resolveName(string $name): string
    {
        if (isset($this->resolvedNameCache[$name])) {
            return $this->resolvedNameCache[$name];
        }

        $normalized = self::normalizeTemplateName($name);

        return $this->resolvedNameCache[$name] = $this->basePath . '/' . $normalized . $this->extension;
    }

    /**
     * Reduce a template name to a safe `dir/dir/file` path.
     *
     * Dots, slashes, and backslashes separate segments, so `admin.user`, `admin/user`
     * and `admin\user` are equivalent. Each segment is checked, so unexpected forms are
     * rejected rather than passed through.
     *
     * A `..` produces empty segments and fails the empty-segment check. The error message names the parent reference in that case.
     *
     * @throws ClarityException When the name is absolute, has an empty segment, or contains a control character (C0 range or DEL).
     */
    private static function normalizeTemplateName(string $name, bool $throw = true): string
    {
        // A leading `/` or `\`, or a drive prefix (`C:`), denotes an absolute
        // location. The drive prefix is refused even without a following
        // separator, so `C:foo` is rejected too.
        $isAbsolute = $name !== ''
            && ($name[0] === '/'
                || $name[0] === '\\'
                || (($name[1] ?? '') === ':' && \ctype_alpha($name[0])));

        if ($isAbsolute) {
            if (!$throw) {
                return '';
            }
            throw self::invalidTemplateName($name, 
                'an absolute name resolves outside the view path. A template is addressed from the view path downward; '
                    . 'to read another tree, register it as a namespace with addNamespace().'
            );
        }

        // All three separators are equivalent, and the result is *already* the
        // normalized path — it is only inspected further, never rebuilt.
        $path = \strtr($name, './\\', '///');

        // One scan instead of one per segment. `\x7F` (DEL) is as unsafe in a
        // path as the C0 range; `!== 0` also covers a `preg_match()` error.
        if (\preg_match('/[\x00-\x1F\x7F]/', $path) !== 0) {
            if (!$throw) {
                return '';
            }
            throw self::invalidTemplateName($name, 'it contains a control character.');
        }

        // A `..` collapses into empty segments, so this covers parent references
        // too; only the message names the actual cause.
        if (
            $path === ''
                || $path[0] === '/'
                || \str_ends_with($path, '/')
                || \str_contains($path, '//')
        ) {
            if (!$throw) {
                return '';
            }
            throw self::invalidTemplateName($name, \str_contains($name, '..')
                ? "a '..' segment resolves outside the view path by addressing a parent directory. "
                    . 'To read another tree, register it as a namespace with addNamespace().'
                : 'it has an empty path segment (check for a leading or doubled separator).'
            );
        }

        return $path;
    }

    /**
     * Uniform framing for every rejection in normalizeTemplateName().
     */
    private static function invalidTemplateName(string $name, string $reason): ClarityException
    {
        return new ClarityException(\sprintf("Template name '%s' is not valid: %s", $name, $reason));
    }

    /**
     * @inheritDoc
     */
    public function getSubLoaders(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     *
     * Walks the base path and yields each file whose name ends in the configured
     * extension, expressed the way {@see load()} accepts it: a forward-slash path
     * relative to the base path with the extension removed.
     *
     * Only real directories are descended into. Following a symlinked directory
     * could walk out of the base path or loop forever, so entries reported as
     * links are skipped; a template reached through a link is still loadable by
     * name, it just is not discovered. Dotfiles and dot-directories are skipped as
     * well — they are tool metadata, not templates.
     *
     * A name that {@see normalizeTemplateName()} would reject is skipped rather
     * than yielded, because `load()` could never serve it and warmup would report
     * a failure for a template that does not exist.
     *
     * @return iterable<string>
     */
    public function listTemplates(): iterable
    {
        if (!\is_dir($this->basePath)) {
            return;
        }

        $suffix = $this->extension;

        yield from $this->scan($this->basePath, '', $suffix);
    }

    /**
     * Recursive half of {@see listTemplates()}.
     *
     * @param string $directory Absolute directory to read.
     * @param string $prefix    Slash-separated path of $directory below the base path.
     * @param string $suffix    Extension to strip, including the leading dot.
     * @return iterable<string>
     */
    private function scan(string $directory, string $prefix, string $suffix): iterable
    {
        $entries = @\scandir($directory);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue;
            }

            $path = $directory . \DIRECTORY_SEPARATOR . $entry;

            if (\is_dir($path)) {
                if (\is_link($path)) {
                    continue;
                }

                yield from $this->scan($path, $prefix . $entry . '/', $suffix);
                continue;
            }

            if (!\is_file($path) || \is_link($path)) {
                continue;
            }

            if ($suffix !== '' && !\str_ends_with($entry, $suffix)) {
                continue;
            }

            $name = $prefix . ($suffix === '' ? $entry : \substr($entry, 0, -\strlen($suffix)));

            if (self::normalizeTemplateName($name, false) === '') {
                continue;
            }

            yield $name;
        }
    }

}

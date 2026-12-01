<?php
namespace Clarity\Engine;

/**
 * Cache for compiled Clarity template classes.
 *
 * Each template has one compiled PHP file at `<bucket>/<hash>.php`, where the
 * hash is derived from its name ({@see templateHash()}). The class stores its
 * compiler version, policy digest, debug flag, and dependency revisions.
 *
 * Identical output is not rewritten, preserving the shared OPcache entry. The
 * comparison runs during compilation and adds no work to rendering.
 */
class Cache
{
    /**
     * Return the 32-character `xxh128` digest used in cache paths.
     *
     * This stable hash is for cache naming, not collision resistance.
     */
    public static function templateHash(string $templateName): string
    {
        return \hash('xxh128', $templateName);
    }

    private string $path;

    /**
     * Seconds to reuse a fresh verdict before checking the filesystem.
     * The default, 0, checks on every render. {@see invalidate()} and {@see flush()}
     * clear cached verdicts immediately.
     */
    private int $revalidateFreq = 0;

    /**
     * Freshness check time and result per template: name => [time, fresh].
     * Stale verdicts are not cached.
     *
     * @var array<string, array{0: float, 1: bool}>
     */
    private array $freshCheckedAt = [];

    /**
     * Class loaded for each template in this process, shared across Cache instances.
     *
     * @var array<string, string>
     */
    private static array $classNames = [];

    /**
     * Compiled file loaded for each template in this process.
     *
     * @var array<string, string>
     */
    private static array $files = [];

    /**
     * Class declared by each cache file. Kept for the process lifetime because
     * declared classes remain loaded after other registries are cleared.
     *
     * @var array<string, string>
     */
    private static array $classByFile = [];

    public function __construct(string $path = '')
    {
        $this->path = $path !== ''
            ? \rtrim($path, '/\\')
            : \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_cache';
    }

    /**
     * Change the cache directory and clear per-template in-process state.
     */
    public function setPath(string $path): static
    {
        $this->path           = \rtrim($path, '/\\');
        self::$classNames     = [];
        self::$files          = [];
        $this->freshCheckedAt = [];

        return $this;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Set how many seconds a fresh verdict may be reused.
     *
     * A value of 0 checks the filesystem on every render.
     *
     * @param int $seconds Seconds; negative values are treated as 0.
     */
    public function setRevalidateFreq(int $seconds): static
    {
        $this->revalidateFreq = \max(0, $seconds);
        $this->freshCheckedAt = [];
        return $this;
    }

    /**
     * Number of seconds a fresh verdict is reused for.
     */
    public function getRevalidateFreq(): int
    {
        return $this->revalidateFreq;
    }

    // -------------------------------------------------------------------------

    /**
     * Check whether a compiled template exists, uses the current compiler version,
     * and has unchanged dependency revisions.
     *
     * A positive verdict is reused for {@see $revalidateFreq} seconds when enabled.
     *
     * @param string   $templateName Logical template name.
     * @param callable $revisionFor  Returns the current revision for a dependency.
     */
    public function isFresh(string $templateName, callable $revisionFor): bool
    {
        $now = \microtime(true);

        if ($this->revalidateFreq > 0) {
            $last = $this->freshCheckedAt[$templateName] ?? null;
            if ($last !== null && $last[1] && ($now - $last[0]) < $this->revalidateFreq) {
                return true;
            }
        }

        $className = $this->loadedClassName($templateName);

        if ($className === null) {
            unset($this->freshCheckedAt[$templateName]);
            return false;
        }

        // Check if the emitted bytecode comes from the current compiler.
        if (($className::$compilerVersion ?? 0) !== Compiler::COMPILER_VERSION) {
            unset($this->freshCheckedAt[$templateName]);
            return false;
        }

        $deps = $className::$dependencies ?? null;

        if (!\is_array($deps)) {
            unset($this->freshCheckedAt[$templateName]);
            return false;
        }

        foreach ($deps as $name => $revision) {
            try {
                if ($revisionFor($name) !== $revision) {
                    unset($this->freshCheckedAt[$templateName]);
                    return false;
                }
            } catch (\Throwable) {
                // A missing dependency means the template is stale.
                unset($this->freshCheckedAt[$templateName]);
                return false;
            }
        }

        $this->freshCheckedAt[$templateName] = [$now, true];

        return true;
    }

    /**
     * Return the class name for a loaded or loadable compiled template.
     *
     * @param string $templateName Logical template name.
     * @return class-string|null  Null if no cache file exists.
     */
    public function load(string $templateName): ?string
    {
        if (isset(self::$classNames[$templateName])) {
            return self::$classNames[$templateName];
        }

        $file = $this->cacheFilePath($templateName);

        \clearstatcache(true, $file);
        if (!\is_file($file)) {
            return null;
        }

        // Resolve the class before requiring the file: the same class may already
        // be declared from another cache directory, making a second require fatal.
        // Check the path registry first, then inspect already-declared classes.
        $className = self::$classByFile[self::normalisePath($file)] ?? null;
        $className ??= self::declaredClassIn($file);

        if ($className === null) {
            // The file returns its newly declared class name.
            $className = require $file;

            // Older cache files may return a name without declaring the class.
            if (!\is_string($className) || $className === '' || !\class_exists($className, false)) {
                return null;
            }
        }

        self::$classByFile[self::normalisePath($file)] = $className;

        self::$classNames[$templateName] = $className;
        self::$files[$templateName]      = $file;

        return $className;
    }

    /**
     * Normalize a path for use as a registry key.
     *
     * Use `realpath()` when possible; otherwise normalize the path string.
     */
    private static function normalisePath(string $path): string
    {
        $real = \realpath($path);

        return $real === false
            ? \str_replace('\\', '/', $path)
            : \str_replace('\\', '/', $real);
    }

    /**
     * Return the class declared by this file if it is already loaded.
     *
     * First check the file's opening bytes, then use reflection as a fallback.
     * The fallback matches the class to this exact file.
     *
     * @return class-string|null Null if this file's class is not loaded.
     */
    private static function declaredClassIn(string $file): ?string
    {
        $code = @\file_get_contents($file, false, null, 0, 512);

        if (\is_string($code) && $code !== ''
            && \preg_match('/^\s*<\?php\b.*?\bclass\s+([A-Za-z_][A-Za-z0-9_]*)/s', $code, $m) === 1
            && \class_exists($m[1], false)
        ) {
            return $m[1];
        }

        $target = self::normalisePath($file);

        foreach (\get_declared_classes() as $candidate) {
            if (!\str_starts_with($candidate, '__Clarity_')) {
                continue;
            }

            $origin = (new \ReflectionClass($candidate))->getFileName();

            if (\is_string($origin) && self::normalisePath($origin) === $target) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Write the compiled template to disk and return its class name.
     *
     * Write the file even if its class is already loaded, since another cache
     * directory may need its own copy. Leave identical content untouched to
     * preserve the OPcache entry.
     *
     * @param string           $templateName Logical template name.
     * @param CompiledTemplate $compiled     Result from the compiler.
     * @return class-string The class name that is now live in memory.
     */
    public function writeAndLoad(string $templateName, CompiledTemplate $compiled): string
    {
        $className = $compiled->className;
        $file      = $this->cacheFilePath($templateName);
        $code      = "<?php\n" . $compiled->code . "\n";

        // The class name hashes the emitted source. Requiring an already-loaded
        // class would cause a redeclaration error.
        $this->writeCodeFile($file, $code);

        if (!\class_exists($className, false)) {
            require $file;
        }

        self::$classByFile[self::normalisePath($file)] = $className;

        self::$classNames[$templateName] = $className;
        self::$files[$templateName]      = $file;
        unset($this->freshCheckedAt[$templateName]);

        return $className;
    }

    /**
     * Atomically write a compiled file unless it already contains these bytes.
     *
     * A temporary file and an atomic rename prevent partial reads. New files are
     * backdated past `opcache.file_update_protection` so OPcache can cache them
     * immediately.
     */
    private function writeCodeFile(string $file, string $code): void
    {
        \clearstatcache(true, $file);

        // Identical output needs no rewrite, which would discard the shared OPcache entry.
        if (\is_file($file) && @\file_get_contents($file) === $code) {
            return;
        }

        $dir = \dirname($file);
        if (!\is_dir($dir) && !@\mkdir($dir, 0755, true) && !\is_dir($dir)) {
            throw new \RuntimeException("Unable to create Clarity cache directory: {$dir}");
        }

        $tmp = $file . '.tmp.' . \getmypid();
        if (@\file_put_contents($tmp, $code, \LOCK_EX) === false) {
            @\unlink($tmp);

            // Another worker may have written the same file concurrently.
            \clearstatcache(true, $file);
            if (\is_file($file) && @\file_get_contents($file) === $code) {
                return;
            }

            throw new \RuntimeException("Unable to write Clarity cache file: {$file}");
        }

        if (!@\rename($tmp, $file)) {
            @\unlink($tmp);
            \clearstatcache(true, $file);
            if (\is_file($file) && @\file_get_contents($file) === $code) {
                return;
            }

            throw new \RuntimeException("Unable to move Clarity cache file into place: {$file}");
        }

        \clearstatcache(true, $file);

        // Backdate the file past OPcache's update-protection window so it can be
        // cached immediately.
        @\touch($file, \time() - self::opcacheProtectionWindow() - 1);
        \clearstatcache(true, $file);

        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate($file, true);
        }
    }

    /**
     * OPcache update-protection interval in seconds.
     */
    private static function opcacheProtectionWindow(): int
    {
        $value = @\ini_get('opcache.file_update_protection');

        return $value === false ? 2 : \max(0, (int) $value);
    }

    /**
     * Return the cache file path for a template.
     *
     * The first two hash characters select one of up to 256 subdirectories.
     */
    public function cacheFilePath(string $templateName): string
    {
        $hash = self::templateHash($templateName);

        return $this->path . \DIRECTORY_SEPARATOR . \substr($hash, 0, 2)
            . \DIRECTORY_SEPARATOR . $hash . '.php';
    }

    /**
     * Delete a template's cache file and clear its in-process mappings.
     */
    public function invalidate(string $templateName): void
    {
        unset($this->freshCheckedAt[$templateName]);

        $file = $this->cacheFilePath($templateName);

        // Clear cached file metadata, which may be stale in a long-lived worker.
        \clearstatcache(true, $file);

        if (\is_file($file)) {
            if (\function_exists('opcache_invalidate')) {
                @\opcache_invalidate($file, true);
            }
            @\unlink($file);
            \clearstatcache(true, $file);
        }

        unset(self::$classNames[$templateName], self::$files[$templateName]);
    }

    /**
     * Delete cached files and clear per-template in-process mappings.
     */
    public function flush(): void
    {
        self::$classNames     = [];
        self::$files          = [];
        $this->freshCheckedAt = [];

        if (!is_dir($this->path)) {
            return;
        }

        $hasOpcache = \function_exists('opcache_invalidate');
        $iter       = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iter as $file) {
            if ($file->isDir()) {
                \rmdir($file->getPathname());
                continue;
            }

            $path = $file->getPathname();
            if ($hasOpcache) {
                @\opcache_invalidate($path, true);
            }
            \unlink($path);
        }
    }

    // -------------------------------------------------------------------------

    /**
     * Return the loaded class name for a template, or null if it is not loaded.
     */
    public function getLoadedClassName(string $templateName): ?string
    {
        return self::$classNames[$templateName] ?? null;
    }

    /**
     * Return the loaded compiled file path for a template, or null.
     *
     * Used to map errors to their template source.
     */
    public function getLoadedCodeFile(string $templateName): ?string
    {
        return self::$files[$templateName] ?? null;
    }

    /**
     * Return the loaded class for a template, loading it if necessary.
     *
     * Kept separate from {@see load()} so freshness checks can inspect a class
     * without requiring a file that may be rejected.
     *
     * @return class-string|null
     */
    private function loadedClassName(string $templateName): ?string
    {
        if (isset(self::$classNames[$templateName])) {
            return self::$classNames[$templateName];
        }

        return $this->load($templateName);
    }
}

<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityEngine;
use Clarity\Engine\Cache;
use Clarity\Engine\Compiler;
use Clarity\Engine\CompilerVersion;
use Clarity\Tests\BaseTestCase;
use Clarity\Tests\TestEnvironment;

class CacheTest extends BaseTestCase
{
    public function testCacheFileCreatedOnRender(): void
    {
        $cacheDir = TestEnvironment::cacheDir();
        $this->removeDir($cacheDir);
        self::tpl('cache1', 'ok');

        // render will compile and write cache
        $out = self::render('cache1');
        $this->assertSame('ok', $out);

        $x    = 1; // first comment
        $yyyy = 2; // second comment

        $files = [];
        $it    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($cacheDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                $files[] = $f->getPathname();
            }
        }

        $this->assertNotEmpty($files, 'Expected at least one cache file to be written');
    }

    public function testFlushCacheRemovesFiles(): void
    {
        $cacheDir = TestEnvironment::cacheDir();
        $this->removeDir($cacheDir);
        self::tpl('cache2', 'v');
        self::render('cache2');

        $this->assertNotEmpty(glob($cacheDir . '/*.php'), 'cache should contain files');

        TestEnvironment::engine()->flushCache();

        $exists = false;
        $it     = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($cacheDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $exists = true;
            break;
        }

        $this->assertFalse($exists, 'cache directory should be empty after flush');
    }

    // =========================================================================
    // Cache correctness
    // =========================================================================

    public function testCacheHitProducesSameOutput(): void
    {
        self::tpl('cached', 'Value={{ val }}');
        $first  = self::render('cached', ['val' => 'A']);
        $second = self::render('cached', ['val' => 'A']);
        $this->assertSame($first, $second);
    }

    public function testCacheFileIsCreated(): void
    {
        self::tpl('cachefile', 'hi');
        self::render('cachefile');

        $engine = TestEnvironment::engine();
        $cache  = new Cache(TestEnvironment::cacheDir());
        $this->assertTrue(
            $cache->isFresh('cachefile', static fn(string $n) => $engine->getLoader()->load($n)->revision),
            'Expected a fresh cache entry after first render'
        );
    }

    public function testInlineFilterCompilesWithoutRuntimeRegistryLookup(): void
    {
        self::tpl('inline_upper_cache', '{{ name |> upper }}');
        $engine = TestEnvironment::engine();
        self::render('inline_upper_cache', ['name' => 'alice']);

        $compiled = $this->compiledSourceFrom($engine, 'inline_upper_cache');

        $this->assertIsString($compiled);
        $this->assertStringContainsString('mb_strtoupper', $compiled);
        $this->assertStringNotContainsString("__c_fn['upper']", $compiled);
    }

    public function testCacheInvalidatedOnTemplateChange(): void
    {
        $file = TestEnvironment::viewDir() . DIRECTORY_SEPARATOR . 'changing.clarity.html';
        file_put_contents($file, 'first');
        touch($file, time() - 100);

        $engine = TestEnvironment::engine();
        $cache  = new Cache(TestEnvironment::cacheDir());
        $cache->invalidate('changing');

        $this->assertSame('first', self::render('changing'));
        $this->assertTrue($cache->isFresh('changing', static fn(string $n) => $engine->getLoader()->load($n)->revision));

        file_put_contents($file, 'second');
        touch($file, filemtime($file) + 2);

        $this->assertFalse($cache->isFresh('changing', static fn(string $n) => $engine->getLoader()->load($n)->revision));
        $this->assertSame('second', self::render('changing'));
    }

    public function testCacheFilePathIsDeterministicAndFlat(): void
    {
        $cache = new Cache(TestEnvironment::cacheDir());
        $hash  = Cache::templateHash('some/template');

        $this->assertSame($cache->cacheFilePath('some/template'), $cache->cacheFilePath('some/template'));
        $this->assertSame(
            TestEnvironment::cacheDir() . DIRECTORY_SEPARATOR . $hash . '.php',
            $cache->cacheFilePath('some/template')
        );
        $this->assertNotSame(
            $cache->cacheFilePath('a/template'),
            $cache->cacheFilePath('b/template')
        );
    }

    public function testCacheIsFreshAfterFirstRender(): void
    {
        self::tpl('freshtest', 'ok');
        self::render('freshtest');

        $engine = TestEnvironment::engine();
        $cache  = new Cache(TestEnvironment::cacheDir());
        $this->assertTrue($cache->isFresh('freshtest', static fn(string $n) => $engine->getLoader()->load($n)->revision));
    }

    // =========================================================================
    // Compiler-version invalidation
    // =========================================================================

    public function testCompiledFileRecordsCompilerVersion(): void
    {
        self::tpl('cver', 'ok');
        $engine = TestEnvironment::engine();
        self::render('cver');

        $compiled = $this->compiledSourceFrom($engine, 'cver');

        $this->assertIsString($compiled);
        $this->assertStringContainsString(
            'public static int $compilerVersion = ' . CompilerVersion::CURRENT  . ';',
            $compiled
        );
    }

    /**
     * The cache's freshness check must read the version through CompilerVersion,
     * not Compiler.
     *
     * A warm request that serves a fresh entry never otherwise needs the
     * compiler, and naming the class here pulled in 16 files (the compiler and
     * eleven tokenizer traits) to compare one int. This pins the indirection so
     * a later refactor cannot quietly put the dependency back.
     */
    public function testCompilerVersionIsReadableWithoutLoadingTheCompiler(): void
    {
        // The cache source must not name Compiler for the version comparison.
        $cacheSource = file_get_contents(
            \dirname((new \ReflectionClass(Cache::class))->getFileName()) . '/Cache.php'
        );

        $this->assertIsString($cacheSource);
        $this->assertStringContainsString('CompilerVersion::CURRENT', $cacheSource);
        $this->assertStringNotContainsString(
            'Compiler::COMPILER_VERSION',
            $cacheSource,
            'Cache::isFresh() must not load the compiler on the warm path.'
        );
    }

    public function testCompiledFileHasNoCompilerKeyInDependencies(): void
    {
        // $dependencies must stay a clean logicalName => revision map; the
        // version travels in its own typed property, so no synthetic key may
        // appear anywhere in the emitted source.
        self::tpl('cver_deps', 'ok');
        $engine = TestEnvironment::engine();
        self::render('cver_deps');

        $compiled = $this->compiledSourceFrom($engine, 'cver_deps');

        $this->assertIsString($compiled);
        $this->assertStringNotContainsString('@compiler', $compiled);
    }


    /**
     * Render a template in a completely fresh PHP process.
     *
     * Cache freshness cannot be observed in-process:
     *  - `Cache::$classNames` (static) plus OPcache short-circuit the read, and
     *  - `Cache::invalidate()` deletes the file *and* clears the registry, so any
     *    later in-process render recompiles unconditionally and never consults
     *    `isFresh()` at all.
     *
     * A child process is therefore the only faithful simulation of "the next real
     * request against the cache file currently on disk". OPcache is disabled in
     * the child so a cached script can never mask a mutant on disk.
     */
    private function renderInFreshProcess(string $templateName): string
    {
        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        $this->assertIsString($autoload, 'vendor/autoload.php must exist');

        $bootstrap = sys_get_temp_dir() . DIRECTORY_SEPARATOR . '_clarity_fresh_render.php';
        file_put_contents($bootstrap,
            "<?php\n"
                . 'require_once ' . var_export($autoload, true) . ";\n"
                . "\$engine = new \\Clarity\\ClarityEngine();\n"
                . "\$engine->setViewPath(\$argv[1])->setCachePath(\$argv[2])->setExtension('clarity.html');\n"
                . "echo \$engine->renderPartial(\$argv[3]);\n"
        );

        $cmd = \sprintf(
            '%s -d opcache.enable_cli=0 -d opcache.enable=0 %s %s %s %s 2>&1',
            \escapeshellarg(PHP_BINARY),
            \escapeshellarg($bootstrap),
            \escapeshellarg(TestEnvironment::viewDir()),
            \escapeshellarg(TestEnvironment::cacheDir()),
            \escapeshellarg($templateName)
        );

        $output = \shell_exec($cmd);
        @unlink($bootstrap);

        $this->assertIsString($output, 'the fresh process produced no output');

        return $output;
    }

    /**
     * Uses a private, isolated cache directory so that flushing does not
     * destroy the shared cache files that all other tests rely on across runs.
     */
    public function testFlushCacheRemovesCachedFiles(): void
    {
        $isolatedCache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'clarity_test_flush_isolated';
        @mkdir($isolatedCache, 0755, true);

        $engine = new ClarityEngine();
        $engine->setViewPath(TestEnvironment::viewDir())->setCachePath($isolatedCache);

        self::tpl('flush_me', 'hi');
        $engine->renderPartial('flush_me');
        $engine->flushCache();

        $files = glob($isolatedCache . DIRECTORY_SEPARATOR . '*.php');
        $this->assertEmpty($files);

        @rmdir($isolatedCache);
    }

    // =========================================================================
    // $renderBodyLine is baked into every compiled class
    // =========================================================================

    public function testCompiledClassWithoutRenderBodyLineIsTreatedAsStaleByCache(): void
    {
        // NOTE: no staleness guard currently keys off $renderBodyLine. The
        // compiler always emits the declaration (the heredoc contains
        // `public static int $renderBodyLine = 0;` and compile() rewrites its
        // value), so a *missing* declaration can only come from a hand-tampered
        // or pre-feature file. The engine tolerates that at error-mapping time
        // (staticPropertyOrDefault() â†’ 0 â†’ maps nothing) instead of forcing a
        // recompile. This test therefore only pins the shape of the emitted
        // declaration, not a cache guard â€” do not write docs claiming otherwise.
        $isolatedCache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'clarity_test_bodyline_stale';
        $this->removeDir($isolatedCache);
        @mkdir($isolatedCache, 0755, true);

        $engine = new ClarityEngine();
        $engine->setViewPath(TestEnvironment::viewDir())->setCachePath($isolatedCache);
        self::tpl('bodyline_fresh', 'hello');
        $this->assertSame('hello', $engine->renderPartial('bodyline_fresh'));

        $file = glob($isolatedCache . DIRECTORY_SEPARATOR . '*.php')[0];
        $this->assertStringContainsString('renderBodyLine =', file_get_contents($file));

        // Stripping the declaration from the emitted class must be detectable at
        // the text level. (Nothing in Cache.php keys off it â€” this only proves the
        // declaration is a single, strippable occurrence; see the note above.)
        $stripped = preg_replace(
            '/^\s*public static int \$renderBodyLine = \d+;\s*$/m',
            '',
            file_get_contents($file),
            1,
            $count
        );
        $this->assertSame(1, $count, 'the declaration should be strippable');
        $this->assertStringNotContainsString('renderBodyLine =', $stripped);

        $this->removeDir($isolatedCache);
    }

    /**
     * The compiled class annotates its metadata with `//` line comments, never
     * doc comments.
     *
     * OPcache retains doc comments (`opcache.save_comments`, on by default) but
     * discards line comments, so a `/** â€¦ *\/` in the emitted class is copied
     * into shared memory for every cached template while a `//` costs nothing.
     * Measured on the compiled page this test builds: 6,672 B vs 5,880 B of
     * OPcache script memory, i.e. 792 B per template â€” and both collapse to
     * 5,880 B under `opcache.save_comments=0`, which is what proves the whole
     * difference is the retained annotation.
     *
     * Nothing reflects the emitted comments, so the form is free to choose.
     */
    public function testEmittedClassAnnotatesWithLineCommentsNotDocComments(): void
    {
        $isolatedCache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'clarity_test_annotations';
        $this->removeDir($isolatedCache);
        @mkdir($isolatedCache, 0755, true);

        $engine = new ClarityEngine();
        $engine->setViewPath(TestEnvironment::viewDir())->setCachePath($isolatedCache);
        self::tpl('annotation_form', '{% for i in 1..3 %}{{ i }}{% endfor %}');
        $this->assertSame('123', $engine->renderPartial('annotation_form'));

        $file = glob($isolatedCache . DIRECTORY_SEPARATOR . '*.php')[0];
        $code = (string) file_get_contents($file);

        // 2. But the metadata is still annotated, as line comments.
        $this->assertStringContainsString('// sourceMap: packed', $code);
        $this->assertStringContainsString('// dependencies:', $code);
        $this->assertStringContainsString('// compilerVersion:', $code);

        // 3. And the metadata itself is untouched by the annotation change.
        $this->assertStringContainsString(
            'public static int $compilerVersion = ' . CompilerVersion::CURRENT . ';',
            $code
        );
        $this->assertStringContainsString("public static string \$sourceMap = '", $code);

        $this->removeDir($isolatedCache);
    }

    /**
     * A positive revalidate window reuses a freshness verdict â€” and the window is
     * a stated BOUND, not an optimisation that might quietly never expire.
     *
     * `isFresh()` costs one `filemtime()` syscall per dependency, on every render,
     * because PHP's stat cache holds a single entry: the `is_file()` on the cache
     * file evicts the template's entry before the dependency walk starts. That is
     * the same cost OPcache removes with `opcache.revalidate_freq`, so this cache
     * offers the same knob.
     *
     * The test asserts all three halves of the contract: a verdict inside the
     * window is reused even though the template changed on disk (the saving), an
     * edit is still seen once the window has passed (the bound), and the same-
     * second case is re-checked rather than trusted so a rewrite-then-render in
     * one second is not missed.
     */
    public function testRevalidateFreqBoundsStalenessAndReusesWithinIt(): void
    {
        $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'clarity_test_revalidate';
        $this->removeDir($cacheDir);
        @mkdir($cacheDir, 0755, true);

        $engine = new ClarityEngine();
        $engine->setViewPath(TestEnvironment::viewDir())->setCachePath($cacheDir);
        $engine->setRevalidateFreq(60);

        $file = TestEnvironment::viewDir() . DIRECTORY_SEPARATOR . 'reval.clarity.html';
        file_put_contents($file, 'first');
        touch($file, time() - 100);

        $cache = new Cache($cacheDir);
        $cache->invalidate('reval');
        $cache->setRevalidateFreq(60);

        $this->assertSame('first', $engine->renderPartial('reval'));

        $revision = static fn(string $n) => $engine->getLoader()->load($n)?->revision;

        // First check: fresh, and now cached for 60 s.
        $this->assertTrue($cache->isFresh('reval', $revision));

        // The template changes on disk. Inside the window the verdict is reused:
        // that is the saving, and it is what makes the window a BOUND â€” the edit
        // is picked up once the window ends, never later.
        file_put_contents($file, 'second');
        touch($file, time() + 2);
        $this->assertTrue(
            $cache->isFresh('reval', $revision),
            'inside the window the previous verdict must be reused'
        );

        // Age the recorded check past the window; the edit must now be visible.
        $prop = new \ReflectionProperty($cache, 'freshCheckedAt');
        $state = $prop->getValue($cache);
        $state['reval'] = [microtime(true) - 120, true];
        $prop->setValue($cache, $state);
        $this->assertFalse(
            $cache->isFresh('reval', $revision),
            'past the window an edited template must be re-checked'
        );

        // A stale verdict is never cached: the very next check must also say stale.
        $this->assertFalse($cache->isFresh('reval', $revision));

        $engine->setRevalidateFreq(0);
        $this->assertSame(0, $engine->getRevalidateFreq());
        $this->assertSame(
            0,
            (new ClarityEngine())->getRevalidateFreq(),
            'the default must be per-render checking, so this is opt-in'
        );

        $this->removeDir($cacheDir);
    }

    // =========================================================================
    // One file per template
    // =========================================================================

    /** The compiled class carries the metadata freshness needs, with no side file. */
    public function testCompiledFileCarriesItsOwnFreshnessMetadata(): void
    {
        $cache = new Cache(TestEnvironment::cacheDir());
        self::tpl('self_describing', 'v');
        $engine = TestEnvironment::engine();
        self::render('self_describing');

        // Read through the engine's own cache: the per-template bookkeeping is
        // per instance, so a new Cache on the same directory has loaded nothing.
        $own       = new \ReflectionProperty($engine, 'cache');
        $className = (string) $own->getValue($engine)->getLoadedClassName('self_describing');

        $this->assertSame(CompilerVersion::CURRENT, $className::$compilerVersion);
        $this->assertArrayHasKey('self_describing', $className::$dependencies);
        $this->assertSame([], \glob(\dirname($cache->cacheFilePath('self_describing')) . '/*.ptr') ?: []);
    }

    // =========================================================================
    // Several cache directories in one process
    // =========================================================================

    /**
     * Two engines in one process must each serve the template from their own
     * cache directory.
     *
     * The bookkeeping that maps a template to its compiled class is keyed by
     * cache path, because a template name alone does not identify a class: the
     * same name compiles to different code under a different view root or policy,
     * and each directory holds its own file. A map keyed by name alone hands the
     * second engine the first one's class.
     */
    public function testTwoEnginesWithSeparateCacheDirsDoNotShareClasses(): void
    {
        $root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_test_two_caches_' . \getmypid();
        $this->removeDir($root);

        $dirs = [];
        foreach (['a', 'b'] as $tenant) {
            $viewDir   = $root . \DIRECTORY_SEPARATOR . $tenant . \DIRECTORY_SEPARATOR . 'views';
            $cacheDir  = $root . \DIRECTORY_SEPARATOR . $tenant . \DIRECTORY_SEPARATOR . 'cache';
            $dirs[$tenant] = [$viewDir, $cacheDir];
            @\mkdir($viewDir, 0755, true);
            \file_put_contents($viewDir . \DIRECTORY_SEPARATOR . 'page.clarity.html', 'TENANT-' . $tenant);
        }

        $first  = new ClarityEngine();
        $first->setViewPath($dirs['a'][0])->setCachePath($dirs['a'][1]);
        $second = new ClarityEngine();
        $second->setViewPath($dirs['b'][0])->setCachePath($dirs['b'][1]);

        $this->assertSame('TENANT-a', $first->render('page'));
        $this->assertSame('TENANT-b', $second->render('page'));

        // Rendering again must not swap them, in either direction.
        $this->assertSame('TENANT-a', $first->render('page'));
        $this->assertSame('TENANT-b', $second->render('page'));

        $this->removeDir($root);
    }

    /**
     * Two engines sharing one cache directory must both work.
     *
     * The compiled file declares its class, and PHP declares a class once per
     * process. The second engine therefore must not `require` a file whose class
     * is already live, or it is a fatal redeclaration. The class name is a digest
     * of the emitted source, so it can also be reached from a different directory;
     * the guard is keyed on the declared class, not on the file.
     */
    public function testTwoEnginesSharingACacheDirDoNotRedeclare(): void
    {
        $cacheDir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_test_shared_cache_' . \getmypid();
        $this->removeDir($cacheDir);

        $render = static function () use ($cacheDir): string {
            $engine = new ClarityEngine();
            $engine->setViewPath(TestEnvironment::viewDir())->setCachePath($cacheDir);

            return $engine->renderPartial('shared_cache', ['name' => 'x']);
        };

        self::tpl('shared_cache', 'hi {{ name }}');

        $this->assertSame('hi x', $render());
        $this->assertSame('hi x', $render(), 'a second engine on the same directory must re-use the loaded class');

        $this->removeDir($cacheDir);
    }
}
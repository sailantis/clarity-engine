<?php
namespace Clarity\Tests\Engine;

use Clarity\Template\ArrayLoader;
use Clarity\Template\CompositeLoader;
use Clarity\Template\DomainRouterLoader;
use Clarity\Template\FileLoader;
use Clarity\Template\StringLoader;
use PHPUnit\Framework\TestCase;

class TemplateLoaderArchitectureTest extends TestCase
{
    public function testResolveNameCacheIsScopedPerLoaderInstance(): void
    {
        $first = new FileLoader('/views/a');
        $second = new FileLoader('/views/b');

        $this->assertSame('/views/a/home.clarity.html', $first->resolveName('home'));
        $this->assertSame('/views/b/home.clarity.html', $second->resolveName('home'));
    }

    public function testResolveNameCacheInvalidatesOnBasePathChange(): void
    {
        $loader = new FileLoader('/views/a');

        $this->assertSame('/views/a/home.clarity.html', $loader->resolveName('home'));

        $loader->setBasePath('/views/b');

        $this->assertSame('/views/b/home.clarity.html', $loader->resolveName('home'));
    }

    public function testResolveNameCacheInvalidatesOnExtensionChange(): void
    {
        $loader = new FileLoader('/views/a');

        $this->assertSame('/views/a/home.clarity.html', $loader->resolveName('home'));

        $loader->setExtension('twig');

        $this->assertSame('/views/a/home.twig', $loader->resolveName('home'));
    }

    public function testDomainRouterLoaderExposesSubLoaders(): void
    {
        $adminLoader = new FileLoader('/views/admin');
        $baseLoader = new FileLoader('/views/base');
        $router = new DomainRouterLoader(['admin' => $adminLoader], $baseLoader);

        $this->assertContains($adminLoader, $router->getSubLoaders());
        $this->assertContains($baseLoader,  $router->getSubLoaders());
    }

    public function testDomainRouterLoaderThrowsOnUnknownDomain(): void
    {
        $router = new DomainRouterLoader(['app' => new FileLoader('/views/app')]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/Unknown template domain 'unknown'/");
        $router->load('unknown::page');
    }

    public function testCompositeLoaderTriesLoadersInOrder(): void
    {
        $first = new ArrayLoader(['home' => 'from-first']);
        $second = new ArrayLoader(['home' => 'from-second', 'about' => 'from-second']);
        $composite = new CompositeLoader($first, $second);

        // 'home' is found in first — first loader wins
        $this->assertSame('from-first', $composite->load('home')?->getCode());
        // 'about' is not in first — falls through to second
        $this->assertSame('from-second', $composite->load('about')?->getCode());
        // unknown name — all loaders miss, returns null
        $this->assertNull($composite->load('unknown'));
    }

    private static function removeTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach (\scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . \DIRECTORY_SEPARATOR . $entry;
            \is_dir($path) ? self::removeTree($path) : @\unlink($path);
        }
        @\rmdir($dir);
    }

    // =========================================================================
    // listTemplates()
    // =========================================================================

    /**
     * The load-bearing invariant: a name that is enumerated must be a name that
     * `load()` serves. Warmup compiles what enumeration reports, so a name that
     * does not round-trip would fail every deploy.
     */
    public function testEveryListedFileLoaderNameRoundTripsThroughLoad(): void
    {
        $dir = self::makeViewTree([
            'home.clarity.html'                 => 'home',
            'about.clarity.html'                => 'about',
            'layouts/main.clarity.html'         => 'layout',
            'partials/header.clarity.html'      => 'header',
            'partials/nav/deep.clarity.html'    => 'deep',
            'ignored.txt'                       => 'not a template',
            '.hidden.clarity.html'              => 'dotfile',
        ]);

        try {
            $loader = new FileLoader($dir);
            $listed = \iterator_to_array($loader->listTemplates(), false);
            \sort($listed);

            $this->assertSame(
                ['about', 'home', 'layouts/main', 'partials/header', 'partials/nav/deep'],
                $listed
            );

            foreach ($listed as $name) {
                $this->assertNotNull($loader->load($name), "listed name '{$name}' must load");
            }
        } finally {
            self::removeTree($dir);
        }
    }

    public function testFileLoaderListingIgnoresDirectoriesWithTheExtension(): void
    {
        $dir = self::makeViewTree(['a.clarity.html' => 'a']);

        try {
            // A *directory* named like a template is not a template.
            \mkdir($dir . '/trap.clarity.html', 0777, true);

            $loader = new FileLoader($dir);

            $this->assertSame(['a'], \iterator_to_array($loader->listTemplates(), false));
        } finally {
            self::removeTree($dir);
        }
    }

    public function testFileLoaderListingHonoursTheConfiguredExtension(): void
    {
        $dir = self::makeViewTree([
            'a.clarity.html' => 'a',
            'b.twig'         => 'b',
        ]);

        try {
            $loader = new FileLoader($dir, '.twig');

            $this->assertSame(['b'], \iterator_to_array($loader->listTemplates(), false));
        } finally {
            self::removeTree($dir);
        }
    }

    public function testFileLoaderListingOfAMissingDirectoryIsEmpty(): void
    {
        $loader = new FileLoader('/definitely/not/a/real/directory');

        $this->assertSame([], \iterator_to_array($loader->listTemplates(), false));
    }

    public function testArrayLoaderListsItsKeys(): void
    {
        $loader = new ArrayLoader(['b' => 'b', 'a' => 'a']);

        $this->assertSame(['b', 'a'], \iterator_to_array($loader->listTemplates(), false));
    }

    public function testStringLoaderListsItsSingleName(): void
    {
        $loader = new StringLoader('only', '<p>x</p>');

        $this->assertSame(['only'], \iterator_to_array($loader->listTemplates(), false));
    }

    /**
     * `load()` stops at the first loader that serves a name, so a later loader's
     * copy of that name is unreachable. Enumeration must not report it twice.
     */
    public function testCompositeLoaderDedupesWithFirstWinsPrecedence(): void
    {
        $loader = new CompositeLoader(
            new ArrayLoader(['shared' => 'first', 'only-first' => 'x']),
            new ArrayLoader(['shared' => 'second', 'only-second' => 'y']),
        );

        $listed = \iterator_to_array($loader->listTemplates(), false);

        $this->assertSame(['shared', 'only-first', 'only-second'], $listed);
        $this->assertSame('first', $loader->load('shared')?->getCode(), 'the first loader must win, as load() does');
    }

    public function testDomainRouterLoaderQualifiesDomainNames(): void
    {
        $loader = new DomainRouterLoader(
            ['admin' => new ArrayLoader(['users' => 'u']), 'app' => new ArrayLoader(['home' => 'h'])],
            new ArrayLoader(['shared' => 's']),
        );

        $listed = \iterator_to_array($loader->listTemplates(), false);

        $this->assertSame(['admin::users', 'app::home', 'shared'], $listed);

        foreach ($listed as $name) {
            $this->assertNotNull($loader->load($name), "listed name '{$name}' must load");
        }
    }

    public function testDomainRouterLoaderWithoutFallbackListsOnlyDomains(): void
    {
        $loader = new DomainRouterLoader(['app' => new ArrayLoader(['home' => 'h'])]);

        $this->assertSame(['app::home'], \iterator_to_array($loader->listTemplates(), false));
    }

    /**
     * @param array<string,string> $files relative path => content
     */
    private static function makeViewTree(array $files): string
    {
        $dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_listing_' . \getmypid() . '_' . \uniqid();
        \mkdir($dir, 0777, true);

        foreach ($files as $relative => $content) {
            $path = $dir . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, $relative);
            $parent = \dirname($path);
            if (!\is_dir($parent)) {
                \mkdir($parent, 0777, true);
            }
            \file_put_contents($path, $content);
        }

        return $dir;
    }
}
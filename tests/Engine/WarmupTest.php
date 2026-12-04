<?php
namespace Clarity\Tests\Engine;

use Clarity\Engine\Cache;
use Clarity\Engine\Policy;
use Clarity\Engine\WarmupResult;
use Clarity\Template\ArrayLoader;
use Clarity\Template\CompositeLoader;
use Clarity\Template\FileLoader;
use Clarity\Template\TemplateLoader;
use Clarity\Tests\BaseTestCase;
use Clarity\Tests\TestClarityEngine;
use Clarity\Tests\TestEnvironment;

/**
 * Warmup compiles templates ahead of the first request.
 *
 * The contract these tests pin is mostly about what must NOT happen: one broken
 * template must not stop the run, must not leave a temporary file behind, and must
 * not delete a cache file that a previous release wrote.
 */
final class WarmupTest extends BaseTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_warmup_' . \getmypid() . '_' . \uniqid();
        \mkdir($this->dir . '/views', 0777, true);
        \mkdir($this->dir . '/cache', 0777, true);
    }

    protected function tearDown(): void
    {
        self::removeDir($this->dir);
    }

    private function engine(array $templates): TestClarityEngine
    {
        $engine = new TestClarityEngine();
        $engine->setLoader(new ArrayLoader($templates));
        $engine->setCachePath($this->dir . '/cache');

        return $engine;
    }

    private function cacheFiles(): array
    {
        return \glob($this->dir . '/cache/*.php') ?: [];
    }

    private function tempFiles(): array
    {
        return \glob($this->dir . '/cache/*.tmp.*') ?: [];
    }

    public function testWarmsEveryTemplateTheLoaderEnumerates(): void
    {
        $engine = $this->engine([
            'one' => '<p>{{ x }}</p>',
            'two' => '<p>{{ y }}</p>',
        ]);

        $result = $engine->warmCache();

        self::assertTrue($result->ok());
        self::assertCount(2, $result->written);
        self::assertSame(['one', 'two'], $this->sortedKeys($result->written));
        self::assertCount(2, $this->cacheFiles());
    }

    public function testSecondRunReportsUnchangedAndLeavesTheFileAlone(): void
    {
        $engine = $this->engine(['stable' => '<p>{{ x }}</p>']);

        $engine->warmCache();
        $files = $this->cacheFiles();
        self::assertCount(1, $files);

        $mtime = \filemtime($files[0]);

        // Wait out the filesystem's mtime granularity so a rewrite would show.
        \sleep(1);
        $result = $engine->warmCache();

        self::assertTrue($result->ok());
        self::assertSame([], $result->written);
        self::assertSame(['stable'], $this->sortedKeys($result->unchanged));
        self::assertSame($mtime, \filemtime($this->cacheFiles()[0]), 'an unchanged template must not be rewritten');
    }

    /**
     * A page that extends a layout and includes a partial must leave a cache entry
     * for all three. The partial is the important one: it is inlined into its
     * parent, so nothing else in the system would ever name it.
     */
    public function testWarmsPartialsThatAreOnlyEverIncluded(): void
    {
        $engine = $this->engine([
            'page'     => "{% extends \"layout\" %}{% block body %}{% include \"frag\" %}{% endblock %}",
            'layout'   => '<html>{% block body %}{% endblock %}</html>',
            'frag'     => '<span>{{ x }}</span>',
        ]);

        $result = $engine->warmCache();

        self::assertTrue($result->ok());
        self::assertSame(['frag', 'layout', 'page'], $this->sortedKeys($result->written));
    }

    /**
     * The point of the `TOKEN_PARSE` check: a template that would fail at render
     * time fails at deploy time instead, and nothing unloadable reaches the disk.
     */
    public function testABrokenTemplateIsReportedAndDoesNotStopTheRun(): void
    {
        $engine = $this->engine([
            'good'   => '<p>{{ x }}</p>',
            'broken' => '{% if %}unclosed',
            'also'   => '<p>{{ y }}</p>',
        ]);

        $result = $engine->warmCache();

        self::assertFalse($result->ok());
        self::assertArrayHasKey('broken', $result->failed);
        self::assertSame(['also', 'good'], $this->sortedKeys($result->written), 'other templates still warm');
        self::assertSame([], $this->tempFiles(), 'a failure must not leave a temporary file behind');
    }

    public function testAFailureIsATemplateExceptionNamingTheTemplate(): void
    {
        $engine = $this->engine(['broken' => '{% if %}unclosed']);

        $result = $engine->warmCache();
        $error  = $result->failed['broken'];

        self::assertInstanceOf(\Clarity\ClarityException::class, $error);
        self::assertSame('broken', $error->templateName);
    }

    /**
     * A failed compile must not destroy what a previous release wrote: rollback is
     * "do not promote", which only works if the old cache file is still there.
     */
    public function testAFailureDoesNotDeleteAnExistingCacheFile(): void
    {
        $engine = $this->engine(['page' => '<p>{{ x }}</p>']);
        $engine->warmCache();
        $files = $this->cacheFiles();
        self::assertCount(1, $files);
        $before = (string) \file_get_contents($files[0]);

        // Same name, now broken: the old file must survive.
        $broken = $this->engine(['page' => '{% if %}unclosed']);
        $result = $broken->warmCache();

        self::assertFalse($result->ok());
        self::assertSame([$files[0]], $this->cacheFiles());
        self::assertSame($before, \file_get_contents($files[0]));
    }

    public function testExplicitNamesOverrideEnumeration(): void
    {
        $engine = $this->engine([
            'one' => '<p>{{ x }}</p>',
            'two' => '<p>{{ y }}</p>',
        ]);

        $result = $engine->warmCache(['two']);

        self::assertTrue($result->ok());
        self::assertSame(['two'], $this->sortedKeys($result->written));
    }

    public function testUnknownExplicitNameIsAFailureNotAnException(): void
    {
        $engine = $this->engine(['one' => '<p>{{ x }}</p>']);

        $result = $engine->warmCache(['missing']);

        self::assertFalse($result->ok());
        self::assertArrayHasKey('missing', $result->failed);
    }

    public function testEmptyLoaderIsOkWithNothingToDo(): void
    {
        $result = $this->engine([])->warmCache();

        self::assertTrue($result->ok());
        self::assertSame(0, $result->total());
        self::assertSame('no templates', $result->summary());
    }

    public function testSummaryReportsEachOutcome(): void
    {
        $result = new WarmupResult(['a' => 10, 'b' => 20], ['c' => 30], ['d' => new \RuntimeException('x')]);

        self::assertSame(4, $result->total());
        self::assertSame('2 written, 1 unchanged, 1 failed', $result->summary());
    }

    /**
     * Warming must use the engine's own policy. A compiled class records a policy
     * digest, so a warmup under the default policy would be rejected on the first
     * render under a different one and the template recompiled — silently
     * defeating the whole point.
     */
    public function testWarmedTemplatesAreNotRecompiledWhenRendered(): void
    {
        $policy = Policy::default()->denyRule('escapeHtml');
        $engine = TestClarityEngine::withPolicy($policy, [
            'viewPath'  => $this->dir . '/views',
            'cachePath' => $this->dir . '/cache',
            'extension' => 'clarity.html',
        ]);
        $engine->setLoader(new ArrayLoader(['page' => '<p>{{ x }}</p>']));

        $warm = $engine->warmCache();
        self::assertTrue($warm->ok());

        $files = $this->cacheFiles();
        self::assertCount(1, $files);
        $mtime = \filemtime($files[0]);

        \sleep(1);
        $classes = [];
        $engine->render('page', ['x' => 'y']);

        // A recompile would rewrite the file (and change its mtime).
        self::assertSame($mtime, \filemtime($this->cacheFiles()[0]), 'warmed template must not be recompiled');
    }

    /**
     * The warmup path must not declare the classes it writes, or warming a large
     * view directory would hold every template class in memory.
     */
    public function testWarmingDoesNotLoadTheCompiledClasses(): void
    {
        $engine = $this->engine(['probe' => '<p>{{ x }}</p>']);

        $engine->warmCache();

        $files = $this->cacheFiles();
        self::assertCount(1, $files);

        // The class name is baked into the file as its declared name; assert it is
        // not declared in this process.
        $source = (string) \file_get_contents($files[0]);
        \preg_match('/class\s+(\w+)/', $source, $m);
        self::assertNotEmpty($m[1] ?? '', 'the compiled file must declare a class');
        self::assertFalse(\class_exists($m[1], false), 'warmup must not load the compiled class');
    }

    public function testWarmupWorksThroughACompositeLoader(): void
    {
        $engine = new TestClarityEngine();
        $engine->setCachePath($this->dir . '/cache');
        $engine->setLoader(new CompositeLoader(
            new ArrayLoader(['first' => '<p>{{ a }}</p>']),
            new ArrayLoader(['second' => '<p>{{ b }}</p>']),
        ));

        $result = $engine->warmCache();

        self::assertTrue($result->ok());
        self::assertSame(['first', 'second'], $this->sortedKeys($result->written));
    }

    public function testWarmupWorksThroughAFileLoader(): void
    {
        \mkdir($this->dir . '/views/nested', 0777, true);
        \file_put_contents($this->dir . '/views/top.clarity.html', '<p>{{ a }}</p>');
        \file_put_contents($this->dir . '/views/nested/deep.clarity.html', '<p>{{ b }}</p>');

        $engine = new TestClarityEngine();
        $engine->setCachePath($this->dir . '/cache');
        $engine->setLoader(new FileLoader($this->dir . '/views'));

        $result = $engine->warmCache();

        self::assertTrue($result->ok());
        self::assertSame(['nested/deep', 'top'], $this->sortedKeys($result->written));
    }

    /**
     * @param array<string,mixed> $map
     * @return list<string>
     */
    private function sortedKeys(array $map): array
    {
        $keys = \array_keys($map);
        \sort($keys);

        return $keys;
    }
}

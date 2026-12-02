<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * Source text that only LOOKS like a tag must never change the structure.
 *
 * Before the pre-scan refactor, inheritance, blocks, macros and `{% php %}` were
 * found by regex over raw source. Comments and string literals were therefore
 * indistinguishable from real tags, and four defects followed:
 *
 *  1. a commented-out `{% extends %}` still switched the template to child mode;
 *  2. a commented-out `{% macro %}` was still defined and callable;
 *  3. a `{{ "{% block x %}" }}` string still overrode the parent's block;
 *  4. a `{{ "{% parent %}" }}` string leaked the internal `{# @source #}`
 *     source-map marker into the rendered HTML.
 *
 * Defect 4 is the one that matters most in production: it corrupts output, and
 * the marker is engine internals appearing in a user's page.
 *
 * These are written as expectations rather than goldens so they read as the
 * specification, independent of what the compiler currently emits.
 */
final class SourceTextIsNotStructureTest extends TestCase
{
    /**
     * Flipped to true by the pre-scan refactor, which removes every
     * `markTestIncomplete()` below. Until then the affected cases are parked so
     * the suite stays green while the defects are still present.
     */
    private const PRE_SCAN_FIXED = true;

    private static int $seq = 0;

    /**
     * @throws \PHPUnit\Framework\SkippedTestError when the defect is still present
     */
    private function skipUntilPreScanFixed(): void
    {
        if (!self::PRE_SCAN_FIXED) {
            self::markTestIncomplete('Blocked on the pre-scan refactor (Phase 1); this case fails today.');
        }
    }

    /**
     * @param array<string,string> $templates
     * @param array<string,mixed>  $vars
     */
    private static function render(array $templates, string $render, array $vars = []): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(self::cacheDir());
        $engine->setLoader(new ArrayLoader($templates));

        return $engine->render($render, $vars);
    }

    private static function cacheDir(): string
    {
        $dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_source_text_' . (++self::$seq);
        @\mkdir($dir, 0755, true);

        return $dir;
    }

    public function testCommentedOutExtendsDoesNotChangeTemplateMode(): void
    {
        $this->skipUntilPreScanFixed();

        $out = self::render([
            'page'   => '{# {% extends "layout" %} #}BODY',
            'layout' => 'LAYOUT',
        ], 'page');

        self::assertSame('BODY', $out, 'A commented-out extends must be inert.');
    }

    public function testCommentedOutMacroIsNotDefined(): void
    {
        $this->skipUntilPreScanFixed();

        $engine = new ClarityEngine();
        $engine->setCachePath(self::cacheDir());
        $engine->setLoader(new ArrayLoader([
            'page' => '{# {% macro m() %}X{% endmacro %} #}{% call m() %}',
        ]));

        // The call must fail: the macro was commented out, so it does not exist.
        $this->expectException(ClarityException::class);

        $engine->render('page');
    }

    public function testBlockPrintedAsTextDoesNotOverrideParent(): void
    {
        $this->skipUntilPreScanFixed();

        $out = self::render([
            'page'   => '{% extends "layout" %}{{ "{% block c %}Y{% endblock %}" }}',
            'layout' => '[{% block c %}X{% endblock %}]',
        ], 'page');

        self::assertSame('[X]', $out, 'A block name inside an output expression is text, not a block.');
    }

    public function testParentPlaceholderInsideStringDoesNotLeakSourceMarker(): void
    {
        $this->skipUntilPreScanFixed();

        $out = self::render([
            'page'   => '{% extends "layout" %}{% block c %}{{ "{% parent %}" }}{% endblock %}',
            'layout' => '[{% block c %}P{% endblock %}]',
        ], 'page');

        // The override REPLACES P, and its content is a string literal, so the
        // layout's brackets end up around the literal text. The point of the test
        // is what is NOT there: the internal source-map marker.
        self::assertSame('[{% parent %}]', $out);
        self::assertStringNotContainsString('{# @source', $out, 'Engine source-map markers must never reach output.');
    }

    public function testParentPlaceholderInsideCommentIsInert(): void
    {
        $this->skipUntilPreScanFixed();

        $out = self::render([
            'page'   => '{% extends "layout" %}{% block c %}{# {% parent %} #}{% endblock %}',
            'layout' => '[{% block c %}P{% endblock %}]',
        ], 'page');

        // The override replaces P, and the only thing in it is a comment, so the
        // layout's brackets end up empty. Critically, no fragment of the comment
        // (`#}`) survives into the output.
        self::assertSame('[]', $out);
    }

    public function testCommentedOutIncludeIsInert(): void
    {
        $out = self::render([
            'page'    => 'a{# {% include "part" %} #}b',
            'part'    => 'SHOULD-NOT-APPEAR',
        ], 'page');

        self::assertSame('ab', $out);
    }

    public function testCommentedOutSetDoesNotBind(): void
    {
        $out = self::render([
            'page' => '{# {% set secret = "leak" %} #}ok',
        ], 'page');

        self::assertSame('ok', $out);
    }

    public function testPhpBlockContainingClosingDelimiterInStringCompiles(): void
    {
        $this->skipUntilPreScanFixed();

        // `%}` inside a PHP string literal is not the end of the tag. The raw-regex
        // extractor truncated this; a scanner sees the string and the `%}` together.
        $engine = new ClarityEngine();
        $engine->setCachePath(self::cacheDir());
        $engine->setPolicy(\Clarity\Engine\Policy::unrestricted());
        $engine->setLoader(new ArrayLoader([
            'page' => '{% php echo "100%}"; %}OK',
        ]));

        self::assertSame('100%}OK', $engine->render('page'));
    }

    public function testTagLookingTextInsideOutputStringIsInert(): void
    {
        $out = self::render([
            'page' => '{{ "{% block b %}N{% endblock %}" }}',
        ], 'page');

        self::assertSame('{% block b %}N{% endblock %}', $out);
    }
}

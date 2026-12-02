<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * Block structure is validated at compile time.
 *
 * These are cases the compiler used to accept silently while producing wrong or
 * partial output: a stray `{% endblock %}` was dropped, an unclosed block lost
 * its body, and a block nested in an `{% if %}` or another block was merged in a
 * way no author intended.
 *
 * Deliberately NOT validated (see the plan): duplicate block names in one
 * template, because a layout may legitimately fill the same block twice.
 */
final class BlockStructureTest extends TestCase
{
    private static int $seq = 0;

    /**
     * @param array<string,string> $templates
     */
    private static function compile(array $templates, string $render): void
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_block_structure_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader($templates));
        $engine->render($render);
    }

    public function testStrayEndblockIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% endblock %}' without a matching '{% block %}'");

        self::compile(['t' => 'a{% endblock %}b'], 't');
    }

    public function testUnclosedBlockIsRejected(): void
    {
        $this->expectException(ClarityException::class);

        self::compile(['t' => 'a{% block content %}body'], 't');
    }

    public function testBlockNestedInsideBlockIsAllowed(): void
    {
        // Deliberate divergence from Volt, which forbids this. A layout wrapping a
        // narrower block in more markup is a common and useful pattern, and the
        // merge matches overrides per name at any depth.
        $out = self::renderWith([
            'layout' => '<t>{% block title %}T{% endblock %}</t><m>{% block content %}D{% endblock %}</m>',
            'mid'    => '{% extends "layout" %}{% block title %}<a>{% block short %}S{% endblock %}</a>{% endblock %}',
            'page'   => '{% extends "mid" %}{% block short %}X{% endblock %}',
        ], 'page');

        self::assertSame('<t><a>X</a></t><m>D</m>', $out);
    }

    public function testBlockInsideIfIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("cannot be defined inside '{% if %}'");

        self::compile(['t' => '{% if true %}{% block b %}x{% endblock %}{% endif %}'], 't');
    }

    public function testBlockInsideForIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("cannot be defined inside '{% for %}'");

        self::compile(['t' => '{% for i in [1] %}{% block b %}x{% endblock %}{% endfor %}'], 't');
    }

    public function testErrorNamesTheTemplateAndTheLineOfTheBlock(): void
    {
        try {
            self::compile(['page' => "line1\nline2\n{% if true %}\n{% block b %}x{% endblock %}\n{% endif %}"], 'page');
            self::fail('expected a block-structure error');
        } catch (ClarityException $e) {
            self::assertSame('page', $e->templateName);
            self::assertSame(4, $e->templateLine, 'The error should point at the block, not the if or the file start.');
        }
    }

    /**
     * Regression: the same block in two places is how this site fills both
     * `<meta itemprop="name">` and `<title>` from one `title` block. It must
     * remain legal.
     */
    public function testDuplicateBlockNameIsAllowed(): void
    {
        $out = self::renderWith([
            'layout' => '<meta content="{% block title %}T{% endblock %}"><title>{% block title %}T{% endblock %}</title>',
            'page'   => '{% extends "layout" %}{% block title %}X{% endblock %}',
        ], 'page');

        self::assertSame('<meta content="X"><title>X</title>', $out);
    }

    public function testNestedBlocksInALayoutAreStillAllowedWhenNotOverridden(): void
    {
        // A layout may contain a block with no nesting; this pins that the
        // validation does not reject the ordinary case.
        $out = self::renderWith([
            'layout' => '[{% block a %}A{% endblock %}][{% block b %}B{% endblock %}]',
            'page'   => '{% extends "layout" %}{% block b %}X{% endblock %}',
        ], 'page');

        self::assertSame('[A][X]', $out);
    }

    /**
     * @param array<string,string> $templates
     */
    private static function renderWith(array $templates, string $render): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_block_ok_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader($templates));

        return $engine->render($render);
    }
}

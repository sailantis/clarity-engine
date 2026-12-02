<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\ClarityEngine;
use Clarity\Template\ArrayLoader;
use PHPUnit\Framework\TestCase;

/**
 * `{% call … %}…{% endcall %}`: the caller body is a SLOT, rendered by
 * `{% caller %}`.
 *
 * Twig spells this `caller()`, but it is not a function there either — and in
 * Clarity it cannot be, because the slot body is SOURCE TEXT compiled at the
 * `caller` site. Spelling it as a directive makes it a statement rather than a
 * value, so `{% set x = caller() %}` and `{{ caller() ~ "!" }}` are impossible
 * rather than merely diagnosed.
 *
 * The macro owns the chrome and decides where, whether and how often the body
 * appears:
 *
 *     {% macro card(title) %}<b>{{ title }}</b>[{% caller %}]{% endmacro %}
 *     {% call card("Hi") %}BODY{% endcall %}      -> <b>Hi</b>[BODY]
 *
 * Volt parses this and then discards it (`compileCall()` is `return '';` in the
 * parser package and throws in the framework), so it renders nothing there.
 *
 * Clarity inlines macros, so two things are cheaper than in Twig:
 *  - the body is already in hand at expansion time;
 *  - there is NO arity restriction. Twig binds `caller()` arguments statically
 *    against what the `call` tag declared; here the body simply sees the macro's
 *    parameters as PHP locals, which is why `{% caller %}` takes no argument.
 */
final class CallerSlotTest extends TestCase
{
    private static int $seq = 0;

    /**
     * @param array<string,mixed> $vars
     */
    private static function render(string $template, array $vars = []): string
    {
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_caller_slot_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader(['t' => $template]));

        return $engine->render('t', $vars);
    }

    public function testBodyIsRenderedWhereTheMacroCallsIt(): void
    {
        $out = self::render(
            '{% macro card(t) %}<b>{{ t }}</b>[{% caller %}]{% endmacro %}{% call card("Hi") %}BODY{% endcall %}'
        );

        self::assertSame('<b>Hi</b>[BODY]', $out);
    }

    public function testBodySeesTheMacroParameters(): void
    {
        // No Twig-style arity restriction: `t` is simply a bound local.
        $out = self::render(
            '{% macro card(t) %}[{% caller %}]{% endmacro %}{% call card("Hi") %}{{ t }}{% endcall %}'
        );

        self::assertSame('[Hi]', $out);
    }

    public function testBodyAlsoSeesTheCallerScope(): void
    {
        $out = self::render(
            '{% macro card(t) %}[{% caller %}]{% endmacro %}{% set who = "Ada" %}{% call card("Hi") %}{{ who }}{% endcall %}'
        );

        self::assertSame('[Ada]', $out);
    }

    public function testMacroMayDropTheSlotEntirely(): void
    {
        // The body is lazy: not rendering `caller()` means it never appears.
        $out = self::render(
            '{% macro card(t) %}<b>{{ t }}</b>{% endmacro %}{% call card("Hi") %}DROPPED{% endcall %}'
        );

        self::assertSame('<b>Hi</b>', $out);
    }

    public function testCallWithoutABodyStillWorks(): void
    {
        $out = self::render('{% macro card(t) %}<b>{{ t }}</b>{% endmacro %}{% call card("Hi") %}');

        self::assertSame('<b>Hi</b>', $out);
    }

    public function testEachCallGetsItsOwnBody(): void
    {
        $out = self::render(
            '{% macro c() %}[{% caller %}]{% endmacro %}{% call c() %}A{% endcall %}{% call c() %}B{% endcall %}'
        );

        self::assertSame('[A][B]', $out);
    }

    public function testNestedSlots(): void
    {
        $out = self::render(
            '{% macro outer() %}<{% caller %}>{% endmacro %}'
            . '{% macro inner() %}({% caller %}){% endmacro %}'
            . '{% call outer() %}{% call inner() %}X{% endcall %}{% endcall %}'
        );

        self::assertSame('<(X)>', $out);
    }

    public function testMultiLineBodyKeepsItsMarkupAndExpressions(): void
    {
        $out = self::render(
            "{% macro c() %}[{% caller %}]{% endmacro %}{% call c() %}\n  A\n  {{ 1 + 1 }}\n{% endcall %}"
        );

        self::assertSame("[\n  A\n  2]", $out);
    }

    public function testBodyIsEscapedLikeAnyOtherOutput(): void
    {
        $out = self::render(
            '{% macro c() %}[{% caller %}]{% endmacro %}{% call c() %}{{ html }}{% endcall %}',
            ['html' => '<b>']
        );

        self::assertSame('[&lt;b&gt;]', $out);
    }

    public function testEndcallWithoutCallIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% endcall %}' without a matching");

        self::render('{% endcall %}');
    }

    public function testCallerWithoutASlotIsRejected(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% caller %}' is only valid inside a macro invoked by");

        self::render('{% caller %}');
    }

    public function testCallerOutsideTheSlotLifetimeIsRejected(): void
    {
        // After the call, the slot is gone, so a `{% caller %}` there must not resolve.
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% caller %}' is only valid inside a macro invoked by");

        self::render(
            '{% macro c() %}[{% caller %}]{% endmacro %}{% call c() %}A{% endcall %}{% caller %}'
        );
    }

    // -------------------------------------------------------------------------
    // `caller` is a directive, not a value
    // -------------------------------------------------------------------------

    /**
     * The old `{{ caller() }}` spelling is gone. It is reported as a slot misuse
     * rather than an unregistered function, because the generic message sends the
     * author looking for a policy rule that has nothing to do with the mistake.
     */
    public function testCallerAsAnOutputExpressionIsRefusedWithASlotMessage(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'caller' is not a function: it is a slot directive");

        self::render('{% macro c() %}[{{ caller() }}]{% endmacro %}{% call c() %}A{% endcall %}');
    }

    public function testCallerInAnAssignmentIsRefused(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'caller' is not a function: it is a slot directive");

        self::render('{% macro c() %}{% set x = caller() %}{% endmacro %}{% call c() %}A{% endcall %}');
    }

    public function testCallerInAConditionIsRefused(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'caller' is not a function: it is a slot directive");

        self::render('{% macro c() %}{% if caller() %}Y{% endif %}{% endmacro %}{% call c() %}A{% endcall %}');
    }

    public function testCallerTagTakesNoArguments(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessage("'{% caller %}' takes no arguments");

        self::render('{% macro c() %}{% caller(1) %}{% endmacro %}{% call c() %}A{% endcall %}');
    }

    // -------------------------------------------------------------------------
    // A call inside a macro DEFINITION binds to that definition's caller
    // -------------------------------------------------------------------------

    /**
     * A macro body is spliced at the call site, so a `{% call %}` inside it belongs
     * to that site. Before the fix the inner call was captured against the WHOLE
     * template source, before `extractMacros()` removed the definition, so it bound
     * to the outermost slot: `{% call outer() %}IGNORED{% endcall %}` rendered
     * `IGNORED` inside `inner`.
     */
    public function testACallInsideAMacroDefinitionBindsToItsOwnSlot(): void
    {
        $out = self::render(
            '{% macro inner() %}<i>{% caller %}</i>{% endmacro %}'
            . '{% macro outer() %}<o>{% call inner() %}Z{% endcall %}</o>{% endmacro %}'
            . '{% call outer() %}IGNORED{% endcall %}'
        );

        self::assertSame('<o><i>Z</i></o>', $out);
    }

    /**
     * Same shape, but the outer call supplies an EMPTY body. The inner slot must
     * still render `Z`, not an empty string.
     */
    public function testACallInsideAMacroDefinitionWithAnEmptyOuterBody(): void
    {
        $out = self::render(
            '{% macro inner() %}<i>{% caller %}</i>{% endmacro %}'
            . '{% macro outer() %}<o>{% call inner() %}Z{% endcall %}</o>{% endmacro %}'
            . '{% call outer() %}{% endcall %}'
        );

        self::assertSame('<o><i>Z</i></o>', $out);
    }

    /**
     * The control: the same nesting written at the top level always worked, so it
     * pins that the fix did not change the ordinary path.
     */
    public function testTheSameNestingAtTopLevel(): void
    {
        $out = self::render(
            '{% macro inner() %}<i>{% caller %}</i>{% endmacro %}'
            . '<o>{% call inner() %}Z{% endcall %}</o>'
        );

        self::assertSame('<o><i>Z</i></o>', $out);
    }

    /**
     * A macro definition whose inner call supplies its own body, called twice,
     * keeps its own body each time.
     */
    public function testACallInsideAMacroDefinitionIsPerExpansion(): void
    {
        $out = self::render(
            '{% macro label() %}({% caller %}){% endmacro %}'
            . '{% macro box() %}[{% call label() %}INNER{% endcall %}]{% endmacro %}'
            . '{% call box() %}A{% endcall %}{% call box() %}B{% endcall %}'
        );

        self::assertSame('[(INNER)][(INNER)]', $out);
    }

    public function testSlotWorksInsideInheritance(): void
    {
        // The macro lives in the layout: content outside blocks in a CHILD is
        // discarded by the merge (pre-existing behaviour), so a child-level
        // definition would not survive.
        $engine = new ClarityEngine();
        $engine->setCachePath(\sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'clarity_caller_slot_' . (++self::$seq));
        $engine->setLoader(new ArrayLoader([
            'layout' => '{% macro w() %}<{% caller %}>{% endmacro %}[{% block c %}P{% endblock %}]',
            'page'   => '{% extends "layout" %}{% block c %}{% call w() %}X{% endcall %}{% endblock %}',
        ]));

        self::assertSame('[<X>]', $engine->render('page'));
    }
}

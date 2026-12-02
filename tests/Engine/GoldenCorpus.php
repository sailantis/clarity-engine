<?php
namespace Clarity\Tests\Engine;

/**
 * The template corpus for the golden tests.
 *
 * Each entry pins the COMPLETE observable result of compiling and (where it
 * renders) rendering one template: the emitted class code and the output. The
 * code is normalized (`GoldenCorpus::normalize()`) so it is machine-independent,
 * which makes the recorded value stable enough to review as a diff.
 *
 * Why a corpus rather than per-behaviour assertions: the compiler is about to be
 * restructured (the pre-scan passes move from raw regex over source text onto
 * scanner output). Thousands of small assertions tell you *a* behaviour broke;
 * a golden file tells you the exact bytes that changed, which is how you check
 * that the change was the one you intended.
 *
 * Grouping: the key prefix groups a corpus by area, and `errors` entries record
 * the exception instead of output. Add entries; never "fix" a golden by hand
 * without reading the diff.
 *
 * @internal
 */
final class GoldenCorpus
{
    /**
     * Corpus name => definition.
     *
     * Definition keys:
     *  - `templates`  array<string,string> the template set the loader serves
     *  - `render`     string  which template to render (default: the entry name)
     *  - `vars`       array<string,mixed> the render scope
     *  - `policy`     ?string 'restricted' (default) | 'unrestricted'
     *  - `errors`     bool    record the compile/render exception instead of code
     *
     * @return array<string, array{templates: array<string,string>, render?: string, vars?: array<string,mixed>, policy?: string, errors?: bool}>
     */
    public static function all(): array
    {
        return self::echoGroup()
            + self::accessGroup()
            + self::controlFlowGroup()
            + self::filtersGroup()
            + self::inheritGroup()
            + self::whitespaceGroup()
            + self::errorGroup();
    }

    // -------------------------------------------------------------------------
    // Output expressions
    // -------------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> */
    private static function echoGroup(): array
    {
        return [
            'echo.basic' => [
                'templates' => ['echo.basic' => "{{ message }}\n"],
                'vars'      => ['message' => 'Hello'],
            ],
            'echo.literal-types' => [
                'templates' => ['echo.literal-types' => "{{ 1 }}|{{ 1.5 }}|{{ 'str' }}|{{ true }}|{{ false }}|{{ null }}"],
            ],
            'echo.operators' => [
                'templates' => ['echo.operators' => "{{ 1 + 2 * 3 }}|{{ 1 ~ 2 + 3 }}|{{ 10 - 2 - 3 }}|{{ true and false or true }}|{{ not false }}|{{ 2 ** 3 }}|{{ 7 % 3 }}"],
            ],
            'echo.ternary-coalesce' => [
                'templates' => ['echo.ternary-coalesce' => "{{ a ? 'yes' : 'no' }}|{{ a ?? 'fallback' }}|{{ missing ?? 'd' }}"],
                'vars'      => ['a' => true],
            ],
            'echo.escape-auto' => [
                'templates' => ['echo.escape-auto' => "{{ html }}"],
                'vars'      => ['html' => '<b>"x"</b>'],
            ],
            'echo.escape-raw' => [
                'templates' => ['echo.escape-raw' => "{{ html |> raw }}"],
                'vars'      => ['html' => '<b>"x"</b>'],
            ],
            'echo.escape-marker' => [
                'templates' => ['echo.escape-marker' => "{{ html |> escape }}"],
                'vars'      => ['html' => '<b>"x"</b>'],
            ],
            'echo.escape-policy-denied' => [
                'templates' => ['echo.escape-policy-denied' => "{{ html }}"],
                'vars'      => ['html' => '<b>x</b>'],
                'policy'    => 'no-escape',
            ],
            'echo.test-is' => [
                'templates' => ['echo.test-is' => "{{ 1 is odd }}|{{ 1 is even }}|{{ 2 is even }}|{{ x is defined }}|{{ y is defined }}"],
                'vars'      => ['x' => 1],
            ],
            'echo.test-in' => [
                'templates' => ['echo.test-in' => "{{ 2 in [1, 2] }}|{{ 3 in [1, 2] }}|{{ 3 not in [1, 2] }}"],
            ],
            'echo.bitwise' => [
                'templates' => ['echo.bitwise' => "{{ 4 band 5 }}|{{ 4 bor 5 }}|{{ 4 bxor 5 }}|{{ 4 blsh 1 }}|{{ 4 brsh 1 }}"],
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Variable access
    // -------------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> */
    private static function accessGroup(): array
    {
        $vars = [
            'user'  => (object) ['name' => 'Ada', 'address' => (object) ['city' => 'London']],
            'map'   => ['key' => 'v', 'nested' => ['deep' => 'd']],
            'list'  => ['a', 'b'],
            'index' => 1,
        ];

        return [
            'access.property' => [
                'templates' => ['access.property' => '{{ user.name }}|{{ user.address.city }}'],
                'vars'      => $vars,
            ],
            'access.array-key' => [
                'templates' => ['access.array-key' => '{{ map:key }}|{{ map:nested:deep }}'],
                'vars'      => $vars,
            ],
            'access.index' => [
                'templates' => ['access.index' => '{{ list[0] }}|{{ list[index] }}'],
                'vars'      => $vars,
            ],
            'access.optional' => [
                'templates' => ['access.optional' => '{{ maybe?.name }}|{{ absent?.anything }}'],
                'vars'      => $vars + ['maybe' => null],
            ],
            'access.collection-literal' => [
                'templates' => ['access.collection-literal' => '{{ [1, 2, 3] |> length }}|{{ {a: 1} |> keys |> join(",") }}'],
            ],
            'access.cast' => [
                'templates' => ['access.cast' => '{{ x |> int }}|{{ x |> float }}|{{ x |> string }}|{{ x |> bool }}'],
                'vars'      => ['x' => '3'],
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Control flow
    // -------------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> */
    private static function controlFlowGroup(): array
    {
        return [
            'flow.if-else' => [
                'templates' => ['flow.if-else' => '{% if a %}A{% elseif b %}B{% else %}C{% endif %}'],
                'vars'      => ['a' => false, 'b' => true],
            ],
            'flow.for-values' => [
                'templates' => ['flow.for-values' => '{% for i in items %}{{ i }}{% endfor %}'],
                'vars'      => ['items' => [1, 2, 3]],
            ],
            'flow.for-key-value' => [
                'templates' => ['flow.for-key-value' => '{% for k, v in items %}{{ k }}={{ v }};{% endfor %}'],
                'vars'      => ['items' => ['a' => 1, 'b' => 2]],
            ],
            'flow.for-range' => [
                'templates' => ['flow.for-range' => '{% for i in 1..3 %}{{ i }}{% endfor %}|{% for i in 0...3 %}{{ i }}{% endfor %}'],
            ],
            'flow.for-range-step' => [
                'templates' => ['flow.for-range-step' => '{% for i in 0..10 step 5 %}{{ i }}{% endfor %}'],
            ],
            'flow.for-else' => [
                'templates' => ['flow.for-else' => '{% for i in items %}{{ i }}{% else %}empty{% endfor %}'],
                'vars'      => ['items' => []],
            ],
            'flow.for-else-nested-if' => [
                'templates' => ['flow.for-else-nested-if' => '{% for i in items %}{% if i %}{{ i }}{% endif %}{% else %}empty{% endfor %}'],
                'vars'      => ['items' => []],
            ],
            'flow.nested-loops' => [
                'templates' => ['flow.nested-loops' => '{% for a in xs %}{% for b in ys %}{{ a }}{{ b }}{% endfor %}{% endfor %}'],
                'vars'      => ['xs' => [1, 2], 'ys' => ['x', 'y']],
            ],
            'flow.set' => [
                'templates' => ['flow.set' => "{% set a = 1 %}{% set b = a + 1 %}{{ a }}{{ b }}"],
            ],
            'flow.set-chain-target' => [
                'templates' => ['flow.set-chain-target' => '{% set m = {a: 1} %}{% set m:a = 2 %}{{ m:a }}'],
            ],
            'flow.set-in-if' => [
                'templates' => ['flow.set-in-if' => '{% if true %}{% set q = 5 %}{% endif %}{{ q }}'],
            ],
            'flow.include-static' => [
                'templates' => [
                    'flow.include-static' => 'A{% include "part" %}B',
                    'part'               => 'P{{ x }}',
                ],
                'vars' => ['x' => 1],
            ],
            'flow.include-callable' => [
                'templates' => [
                    'flow.include-callable' => '{{ include("part", {x: 2}) }}',
                    'part'                  => 'P{{ x }}',
                ],
            ],
            'flow.macro' => [
                'templates' => ['flow.macro' => '{% macro card(title, body = "d") %}<h3>{{ title }}</h3><p>{{ body }}</p>{% endmacro %}{% call card("T") %}'],
            ],
            'flow.macro-named-arg' => [
                'templates' => ['flow.macro-named-arg' => '{% macro m(a, b = "b", c = "c") %}{{ a }}{{ b }}{{ c }}{% endmacro %}{% call m("A", c: "C") %}'],
            ],
            'flow.comment' => [
                'templates' => ['flow.comment' => 'a{# dropped #}b'],
            ],
            'flow.comment-multiline' => [
                'templates' => ['flow.comment-multiline' => "a{#\n dropped\n #}b"],
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Filters and functions
    // -------------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> */
    private static function filtersGroup(): array
    {
        return [
            'filter.string' => [
                'templates' => ['filter.string' => '{{ s |> upper }}|{{ s |> lower }}|{{ s |> capitalize }}|{{ s |> title }}|{{ s |> trim }}|{{ s |> striptags }}'],
                'vars'      => ['s' => '  hello world  '],
            ],
            'filter.number' => [
                'templates' => ['filter.number' => '{{ 1234.567 |> number(2) }}|{{ -1.5 |> abs }}|{{ 1.5 |> round }}|{{ 1.2 |> ceil }}|{{ 1.8 |> floor }}'],
            ],
            'filter.array' => [
                'templates' => ['filter.array' => '{{ a |> length }}|{{ a |> keys |> join(",") }}|{{ a |> values |> join(",") }}|{{ a |> first }}|{{ a |> last }}'],
                'vars'      => ['a' => [3, 1, 2]],
            ],
            'filter.slice-merge' => [
                'templates' => ['filter.slice-merge' => '{{ a |> slice(1, 2) |> join(",") }}|{{ a |> merge([9]) |> join(",") }}'],
                'vars'      => ['a' => [1, 2, 3]],
            ],
            'filter.lambda-map' => [
                'templates' => ['filter.lambda-map' => '{{ items |> map(i => i:name) |> join(",") }}'],
                'vars'      => ['items' => [['name' => 'a'], ['name' => 'b']]],
            ],
            'filter.lambda-filter' => [
                'templates' => ['filter.lambda-filter' => '{{ items |> filter(i => i:active) |> map(i => i:name) |> join(",") }}'],
                'vars'      => ['items' => [['name' => 'a', 'active' => true], ['name' => 'b', 'active' => false]]],
            ],
            'filter.lambda-reduce' => [
                'templates' => ['filter.lambda-reduce' => '{{ nums |> reduce(s, v => s + v, 0) }}'],
                'vars'      => ['nums' => [1, 2, 3]],
            ],
            'filter.default-empty' => [
                'templates' => ['filter.default-empty' => "{{ missing |> default('D') }}|{{ e |> empty('E') }}"],
                'vars'      => ['e' => ''],
            ],
            'filter.json' => [
                'templates' => ['filter.json' => '{{ data |> json }}'],
                'vars'      => ['data' => ['a' => 1]],
            ],
            'filter.chained' => [
                'templates' => ['filter.chained' => '{{ s |> trim |> upper |> truncate(5) }}'],
                'vars'      => ['s' => '  hello world  '],
            ],
            'filter.pipe-vs-bar' => [
                'templates' => ['filter.pipe-vs-bar' => '{{ s | upper }}|{{ s |> upper }}'],
                'vars'      => ['s' => 'x'],
            ],
            'filter.replace-split' => [
                'templates' => ['filter.replace-split' => "{{ s |> replace('a', 'A') }}|{{ csv |> split(',') |> join('|') }}"],
                'vars'      => ['s' => 'banana', 'csv' => 'a,b'],
            ],
            'filter.func-call' => [
                'templates' => ['filter.func-call' => '{{ range(1, 3) |> join(",") }}|{{ cycle(["a", "b"], 1) }}'],
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Inheritance
    // -------------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> */
    private static function inheritGroup(): array
    {
        $layout = '<html><title>{% block title %}T{% endblock %}</title><body>{% block content %}D{% endblock %}</body></html>';

        return [
            'inherit.override' => [
                'templates' => [
                    'page'   => '{% extends "layout" %}{% block content %}X{% endblock %}',
                    'layout' => $layout,
                ],
                'render' => 'page',
            ],
            'inherit.partial-override' => [
                'templates' => [
                    'page'   => '{% extends "layout" %}{% block title %}Ti{% endblock %}',
                    'layout' => $layout,
                ],
                'render' => 'page',
            ],
            'inherit.leading-set' => [
                'templates' => [
                    'page'   => '{% extends "layout" %}{% set v = "V" %}{% block content %}{{ v }}{% endblock %}',
                    'layout' => $layout,
                ],
                'render' => 'page',
            ],
            'inherit.multi-level' => [
                'templates' => [
                    'page'  => '{% extends "mid" %}{% block content %}P{% endblock %}',
                    'mid'   => '{% extends "layout" %}{% block title %}M{% endblock %}',
                    'layout' => $layout,
                ],
                'render' => 'page',
            ],
            'inherit.parent-tag' => [
                'templates' => [
                    'page'   => '{% extends "layout" %}{% block content %}<{% parent %}>{% endblock %}',
                    'layout' => $layout,
                ],
                'render' => 'page',
            ],
            'inherit.child-content-ignored' => [
                'templates' => [
                    'page'   => '{% extends "layout" %}IGNORED{% block content %}X{% endblock %}',
                    'layout' => $layout,
                ],
                'render' => 'page',
            ],
            'inherit.empty-block' => [
                'templates' => [
                    'page'   => '{% extends "layout" %}{% block content %}{% endblock %}',
                    'layout' => $layout,
                ],
                'render' => 'page',
            ],
            'inherit.layout-own-comment' => [
                'templates' => [
                    'page'   => '{% extends "layout" %}{% block content %}X{% endblock %}',
                    'layout' => '<html>{# a note #}{% block content %}D{% endblock %}</html>',
                ],
                'render' => 'page',
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Whitespace and text handling
    // -------------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> */
    private static function whitespaceGroup(): array
    {
        return [
            'ws.text-passthrough' => [
                'templates' => ['ws.text-passthrough' => "line1\nline2\n\tindented\n"],
            ],
            'ws.trim-before' => [
                'templates' => ['ws.trim-before' => "a  \n  {%- if true %}b{% endif %}"],
            ],
            'ws.trim-after' => [
                'templates' => ['ws.trim-after' => "{% if true -%}   b{% endif %}"],
            ],
            'ws.trim-both' => [
                'templates' => ['ws.trim-both' => "a {%- if true -%} b{% endif %} c"],
            ],
            'ws.directive-line-collapse' => [
                'templates' => ['ws.directive-line-collapse' => "x\n{% if true %}\ny\n{% endif %}\nz"],
            ],
            'ws.output-gap' => [
                'templates' => ['ws.output-gap' => 'a{{ "" }}b{{ "" }}c'],
            ],
            'ws.text-like-tags' => [
                'templates' => ['ws.text-like-tags' => 'JSON: {"a": 1} and 100% sure'],
            ],
            'ws.utf8' => [
                'templates' => ['ws.utf8' => 'héllo wörld — 日本語 {{ s }}'],
                'vars'      => ['s' => '✓'],
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Error paths
    // -------------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> */
    private static function errorGroup(): array
    {
        return [
            'err.unknown-directive' => [
                'templates' => ['err.unknown-directive' => '{% nosuchdirective %}'],
                'errors'    => true,
            ],
            'err.unclosed-output' => [
                'templates' => ['err.unclosed-output' => '{{ 1'],
                'errors'    => true,
            ],
            'err.unclosed-block-tag' => [
                'templates' => ['err.unclosed-block-tag' => '{% if true'],
                'errors'    => true,
            ],
            'err.unclosed-if' => [
                'templates' => ['err.unclosed-if' => '{% if true %}x'],
                'errors'    => true,
            ],
            'err.stray-endfor' => [
                'templates' => ['err.stray-endfor' => 'x{% endfor %}'],
                'errors'    => true,
            ],
            'err.missing-variable' => [
                'templates' => ['err.missing-variable' => "a\nb\n{{ nope }}"],
                'errors'    => true,
            ],
            'err.wrong-operator' => [
                'templates' => ['err.wrong-operator' => '{{ map.name }}'],
                'vars'      => ['map' => ['a' => 1]],
                'errors'    => true,
            ],
            'err.unknown-filter' => [
                'templates' => ['err.unknown-filter' => '{{ x |> nosuchfilter }}'],
                'vars'      => ['x' => 1],
                'errors'    => true,
            ],
            'err.bad-set-target' => [
                'templates' => ['err.bad-set-target' => '{% set this = 1 %}'],
                'errors'    => true,
            ],
            'err.missing-template' => [
                'templates' => ['err.missing-template' => '{% include "absent" %}'],
                'errors'    => true,
            ],
            'err.unterminated-macro' => [
                'templates' => ['err.unterminated-macro' => '{% macro m() %}x'],
                'errors'    => true,
            ],
        ];
    }
}

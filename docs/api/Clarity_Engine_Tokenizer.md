# Class: Tokenizer

**Full name:** [Clarity\Engine\Tokenizer](../../src/Engine/Tokenizer.php)

Splits a Clarity template source into typed segments and processes
DSL expressions into PHP-ready strings.

Architecture
------------
This class holds the public API, the constants and the per-compilation state;
the behaviour is composed from the traits in `Clarity\Engine\Tokenizer\`
(scanner, expression loop, var-chain parser/emitter, filter & callable
compiler, operator tests, …).  See CONTRIBUTING.md for the trait map.

Segment types (constants on this class)
----------------------------------------
TEXT     – raw HTML/text passed through verbatim
OUTPUT   – {{ expression }}, rendered (escaped by default)
BLOCK    – {% directive %}, control structures and directives
COMMENT  – {# comment #}, dropped from the output

Expression processing
---------------------
The tokenizer converts Clarity expression syntax to valid PHP so the
Compiler can embed it directly.  PHP itself validates the resulting
syntax when the compiled class file is first loaded, so we intentionally
do not perform a full grammar check here.

Conversions performed
• var-chains (foo.bar[x].baz) → $__c_va['foo']['bar'][$__c_va['x']]['baz']
• logical operators:  and → &&,  or → ||,  not → !
• bitwise operators:  bor → |,  band → &,  bxor → ^,  bnot → ~,  blsh → <<,  brsh → >>
• concat operator:    ~   → .
• all other tokens pass through unchanged (PHP validates them)

Pipeline (| or |>)
• Both | and |> act as the filter pipe operator (| is normalized to |> before processing)
• Each step after the pipe is a filter: name  or  name(arg1, arg2)
• Arguments are themselves processed as expressions
• Result: nested $__c_fn['name']($__c_fn['name']($expr, arg), …)

Named arguments
• Clarity uses `:` syntax: filter(precision: 2) or fn(from: "system")
• These are emitted directly as PHP named arguments: `precision: 2`, `from: 'system'`
• PHP validates parameter names and arity at runtime

## Public Constants

- **TEXT** = `1`
- **OUTPUT** = `2`
- **BLOCK** = `3`
- **COMMENT** = `4`
- **KEY_TYPE** = `0`
- **KEY_CONTENT** = `1`
- **KEY_LINE** = `2`
- **KEY_START** = `3`
- **KEY_END** = `4`

## Public methods

### setPrunedFunctions() · <small>[🗎](../../src/Engine/Tokenizer.php#L311)</small>

`public function setPrunedFunctions(array $names): void`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$names` | array | - |  |

**Return value**

- Type: `void`


---

### setContextInjectedFunctions() · <small>[🗎](../../src/Engine/Tokenizer.php#L317)</small>

`public function setContextInjectedFunctions(array $names): void`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$names` | array | - |  |

**Return value**

- Type: `void`


---

### setFilterProbes() · <small>[🗎](../../src/Engine/Tokenizer.php#L333)</small>

`public function setFilterProbes(array $names): void`

Declare the names whose FILTER form (`{{ x |> name }}`) is a pass-through
debug probe: the piped value is dumped to the debug renderer and then
returned unchanged, so a trailing step still sees the original value.

The compiler emits `$__c_sv['<service>'](...)` for these instead of
dispatching `$__c_fn['<name>']`, which is why the probe survives a
user-registered template function of the same name.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$names` | array | - | name => service key |

**Return value**

- Type: `void`


---

### __construct() · <small>[🗎](../../src/Engine/Tokenizer.php#L362)</small>

`public function __construct(): mixed`

Starts with [`Policy::restricted()`](Clarity_Engine_Policy.md#restricted). The engine applies its own policy
through `setPolicy()`.

**Return value**

- Type: `mixed`


---

### processArgumentList() · <small>[🗎](../../src/Engine/Tokenizer.php#L389)</small>

`public function processArgumentList(string $rest): array`

Split a directive argument list into compiled positional and named arguments.

Shared parser for custom-directive handlers that receive a list. It is called by
[`PairedDirectiveTrait::directiveProcessExpr()`](Clarity_Engine_Compiler_PairedDirectiveTrait.md#directiveprocessexpr), where
`$processExpr($rest, true)` resolves to this method. The grammar matches the filter syntax:

    [name: ] expr [, [name: ] expr ...]

An argument beginning with `name:` is named; any other argument is positional. A positional
argument cannot follow a named one, since PHP does not allow it and filter calls compile to
PHP named arguments.

Both lists contain PHP expressions compiled through `processCondition()`, so callers
need not handle the split or the named-argument rules.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$rest` | string | - |  |

**Return value**

- Type: `array`
- Description: <br>[positional PHP expressions, named PHP expressions]

**Throws**

- [ClarityException](Clarity_ClarityException.md)  For an empty argument, a duplicate name, a positional
argument after a named one, or a spread (`...`) outside
an array or object literal.


---

### setPolicy() · <small>[🗎](../../src/Engine/Tokenizer.php#L414)</small>

`public function setPolicy(Clarity\Engine\Policy $policy): void`

Set the policy that compile-time rule checks consult.

The policy's deny-list is copied into a flat map at call time, so the
function-call hot path can use a plain array lookup. Later changes to
the policy are not seen until setPolicy() is called again.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$policy` | [Policy](Clarity_Engine_Policy.md) | - |  |

**Return value**

- Type: `void`


---

### getPolicy() · <small>[🗎](../../src/Engine/Tokenizer.php#L425)</small>

`public function getPolicy(): Clarity\Engine\Policy`

**Return value**

- Type: [Policy](Clarity_Engine_Policy.md)


---

### setAutoEscapeOverride() · <small>[🗎](../../src/Engine/Tokenizer.php#L438)</small>

`public function setAutoEscapeOverride(bool|null $enabled): void`

Force automatic escaping on or off for the expressions compiled next, or
return to the default with null.

Called by the Compiler when entering and leaving an `{% autoescape %}` block.
It only decides whether the AUTOMATIC wrapper is applied; `|> raw`,
`|> escape` and the `escapeHtml` policy rule keep their own meaning.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$enabled` | bool\|null | - |  |

**Return value**

- Type: `void`


---

### getAutoEscapeOverride() · <small>[🗎](../../src/Engine/Tokenizer.php#L444)</small>

`public function getAutoEscapeOverride(): bool|null`

The current `{% autoescape %}` override, or null when no block is open.

**Return value**

- Type: `bool`|`null`


---

### setLocalRoots() · <small>[🗎](../../src/Engine/Tokenizer.php#L464)</small>

`public function setLocalRoots(bool $enabled): void`

Open mode only: emit chain roots as PHP locals (see `$localRoots`).

The Compiler enables this together with the `extract()` seeding, so a
compiler that seeds no locals never emits a local read.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$enabled` | bool | - |  |

**Return value**

- Type: `void`


---

### setRegistry() · <small>[🗎](../../src/Engine/Tokenizer.php#L483)</small>

`public function setRegistry(Clarity\Engine\Registry $registry): void`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$registry` | [Registry](Clarity_Engine_Registry.md) | - |  |

**Return value**

- Type: `void`


---

### setLocalVars() · <small>[🗎](../../src/Engine/Tokenizer.php#L497)</small>

`public function setLocalVars(array $localVars): void`

Update the compile-time local variable context.

Called by the Compiler when entering or exiting a loop scope so that
variable resolution inside the loop uses direct PHP local variables
(e.g. `$item`) rather than $__c_va['item'] array lookups.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$localVars` | array | - | templateVarName → PHP variable string |

**Return value**

- Type: `void`


---

### setDynamicBindings() · <small>[🗎](../../src/Engine/Tokenizer.php#L511)</small>

`public function setDynamicBindings(array $names): void`

Update the set of names bound to a PHP local that is not a `$__c_va`
entry — loop variables and macro parameters.  See `$dynamicBindings`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$names` | array | - |  |

**Return value**

- Type: `void`


---

### tokenize() · <small>[🗎](../../src/Engine/Tokenizer/SegmentScannerTrait.php#L41)</small>

`public function tokenize(string $source): array`

Split a raw template source into an ordered array of segments.

Tag boundaries are located by a quote-aware, brace-depth-aware scanner
rather than a single flat regex. A closing delimiter can appear inside a
string literal (`{{ '}}' }}`), or a brace in the expression can contain
one (`{{ user{k}}}` closes after `user{k}`, not after `user{k`).

Each element is an array keyed by the KEY_TYPE, KEY_CONTENT and KEY_LINE
constants. The type is TEXT, OUTPUT, BLOCK or COMMENT. The line is the
1-based line where the segment starts.

KEY_START and KEY_END give the segment's half-open byte range in $source.
They exist so a caller can cut the source exactly — the pre-scan passes
remove inheritance and macro tags by byte range, which keeps the surviving
text byte-identical and every line number intact. A TEXT segment that was
whitespace-collapsed still reports its ORIGINAL extent, so slicing by
offsets never loses a newline the line arithmetic depends on.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$source` | string | - | Raw template source. |

**Return value**

- Type: `array`

**Throws**

- [ClarityException](Clarity_ClarityException.md)  When a tag is opened and never closed. Stray
closing delimiters in text are emitted as text.


---

### setEscapeContext() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionCoreTrait.php#L23)</small>

`public function setEscapeContext(string $context): void`

Set the output-escaping context for the next processExpression() call.

Called by the Compiler as it tracks the current position in the template.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$context` | string | - | 'html' | 'js' | 'css' |

**Return value**

- Type: `void`


---

### advanceEscapeScan() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionCoreTrait.php#L41)</small>

`public function advanceEscapeScan(string $text): void`

Advance the script-position state over a template TEXT segment.

The Compiler calls this for every text segment, in source order, with the
RAW text — before the post-tag line-break rule, because trimming a newline
would change the answer. It tracks the `<script>` boundaries itself rather
than trusting the escaping context, so a segment that both opens and closes
a script cannot leave the two out of step.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$text` | string | - |  |

**Return value**

- Type: `void`


---

### resetEscapeScan() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionCoreTrait.php#L50)</small>

`public function resetEscapeScan(): void`

Forget the script-position scan. Called once per compiled body, because the
tokenizer is reused across templates.

**Return value**

- Type: `void`


---

### processExpression() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionCoreTrait.php#L73)</small>

`public function processExpression(string $expression): string`

Convert an output expression, `{{ ... }}`, to a PHP expression string.

The pipeline (`|>`) is processed first. The leftmost segment is the
expression, and each following segment is a filter call. Unless the
pipeline contains `raw` (the marker that disables escaping) or a bare
`escape` (the marker that applies it explicitly), the result is escaped for
the current context set by `setEscapeContext()` — see
`escapeExpression()`.

`raw` and `escape` are the two halves of one switch. `raw` leaves the value
alone and cancels the automatic wrapper; `escape` applies the wrapper's
work itself and cancels it, so the value is escaped exactly once. Neither
has an effect outside output position.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$expression` | string | - | Raw expression from inside `{{ ... }}`. |

**Return value**

- Type: `string`
- Description: PHP expression (no leading `<?=` or trailing `?>`).


---

### processCondition() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionCoreTrait.php#L205)</small>

`public function processCondition(string $expression, bool $asObject = false): string`

Convert a Clarity expression without pipeline — used for control
structure conditions (if, for, set) where auto-escape is meaningless.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$expression` | string | - | Raw Clarity expression. |
| `$asObject` | bool | `false` | Whether a brace literal in this expression is an<br>OBJECT literal. Set only by the `object` cast's<br>operand path; every other caller leaves it off, so<br>`{ … }` compiles to a map exactly as before. |

**Return value**

- Type: `string`
- Description: PHP expression.


---

### processLvalue() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionCoreTrait.php#L229)</small>

`public function processLvalue(string $var): string`

Convert a Clarity variable chain to its PHP lvalue equivalent, for the
left-hand side of {% set var = ... %}.

Scope-aware by construction. In open mode the render scope is seeded into
locals, so `{% set a = … %}` compiles to a plain `$a = …`, and reads of `a`
use the same variable. In sandbox mode the target is `$__c_va['a']`. The
choice is made in the chain emitter, so it matches the read path.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$var` | string | - | Clarity variable name (e.g. 'user.name', 'items[0]'). |

**Return value**

- Type: `string`
- Description: PHP lvalue (e.g. '$user', or '$__c_va[\'user\'][\'name\']').


---

### convertVarsAndOps() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionCoreTrait.php#L249)</small>

`public function convertVarsAndOps(string $expr, bool $asObject = false): string`

Convert a Clarity expression (no pipeline) to PHP by:
1. Replacing var-chains with $__c_va[...] accesses
2. Replacing logical/string operators with PHP equivalents
3. Resolving function calls: a registered name, or a PHP function the policy
   allows, compiles. Any other name throws a ClarityException at compile
   time. Use the `|>` filter pipeline for filters.

Strategy: tokenize the expression into atoms (quoted strings, numbers,
identifiers/var-chains, operators, punctuation) and process each atom.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$expr` | string | - |  |
| `$asObject` | bool | `false` | Whether a brace literal here is an object literal.<br>Propagates to the literals AND to parenthesised<br>groups, but not through `[`, whose items are values. |

**Return value**

- Type: `string`


---

### isIdentifierStart() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionSupportTrait.php#L318)</small>

`public static function isIdentifierStart(string $ch): bool`

Whether the character (a single BYTE) can start an identifier.

Mirrors PHP's variable-name rule: a letter, an underscore, or a byte in
0x80-0xFF.  Uses `ord()` rather than ctype_alpha(), which is
locale-dependent and would disagree with the runtime on a non-C locale.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$ch` | string | - |  |

**Return value**

- Type: `bool`


---

### isIdentifierChar() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionSupportTrait.php#L333)</small>

`public static function isIdentifierChar(string $ch): bool`

Whether the character (a single BYTE) can appear inside an identifier.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$ch` | string | - |  |

**Return value**

- Type: `bool`


---

### isIdentifier() · <small>[🗎](../../src/Engine/Tokenizer/ExpressionSupportTrait.php#L347)</small>

`public static function isIdentifier(string $name): bool`

Whether the whole string is one PHP variable name. Validate names with this,
which matches [`Tokenizer::IDENT_RE()`](Clarity_Engine_Tokenizer.md#ident_re).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |

**Return value**

- Type: `bool`


---

### splitArgumentList() · <small>[🗎](../../src/Engine/Tokenizer/FilterCompilerTrait.php#L100)</small>

`public function splitArgumentList(string $rest): array`

Split a directive or macro argument list into pieces that keep their
optional name: `[name: ] expr [, [name: ] expr ...]`.

This is the SPLIT half of `processArgumentList()`: it splits and
names the arguments but compiles nothing, which is what a caller needs
when the arguments are not PHP call arguments. A macro call binds each
piece to the PARAMETER of that name instead of passing it positionally
to PHP.

A piece's name is `null` for a positional argument. The rules are the
ones the tokenizer already applies to call arguments, so a named macro
argument behaves exactly like a named filter argument: positional
arguments cannot follow named ones, names must be unique, and an empty
argument (`a,,b`) is refused. Commas inside quoted strings or nested
`()`/`[]`/`}` do not split.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$rest` | string | - |  |

**Return value**

- Type: `array`

**Throws**

- [ClarityException](Clarity_ClarityException.md)  On an empty argument, a duplicate named argument,
or a positional argument after a named one.


---

### buildFilterCall() · <small>[🗎](../../src/Engine/Tokenizer/FilterCompilerTrait.php#L296)</small>

`public function buildFilterCall(string $filterSegment, string $phpValue): string`

Build a PHP filter call:  $__c_fn['name']($value, arg1, name2: arg2)

For map / filter / reduce the first argument must be either:
  - a lambda expression:  param => expression
  - a filter reference:   'filterName' or "filterName"
Bare variable names are rejected at compile time.

Named arguments (`identifier: expression`) are emitted directly as PHP named
arguments (`identifier: phpExpr`). PHP validates names and arity at runtime.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$filterSegment` | string | - | Clarity filter segment e.g. 'number(2)' or 'upper' |
| `$phpValue` | string | - | Already-converted PHP expression for the input value. |

**Return value**

- Type: `string`
- Description: PHP call expression.


---

### compileIterable() · <small>[🗎](../../src/Engine/Tokenizer/FilterCompilerTrait.php#L717)</small>

`public function compileIterable(string $expression): string`

Compile the subject of `{% for … in … %}`.

The subject is compiled as an ordinary expression. An absent or null list then
reaches PHP's `foreach()`, which raises "foreach() argument must be of type
array|object" and iterates zero times — that diagnostic is an ABSENCE, so
under `strictVariables` denied it is warned rather than thrown, and the loop
simply renders nothing. Both policies therefore need the same code here; the
difference is decided at render time by the error handler.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$expression` | string | - |  |

**Return value**

- Type: `string`


---

### varChainToPhp() · <small>[🗎](../../src/Engine/Tokenizer/VarChainTrait.php#L706)</small>

`public function varChainToPhp(string $chain): string`

Convert a Clarity var-chain string to PHP.

The root is a `$__c_va[...]` lookup, or a PHP local in open mode (see
`rootPhp()`). The examples show the sandbox-mode output:

  foo           → $__c_va['foo']
  foo.bar       → $__c_va['foo']['bar']
  items[0]      → $__c_va['items'][0]
  items[index]  → $__c_va['items'][$__c_va['index']]
  a.b[c.d].e    → $__c_va['a']['b'][$__c_va['c']['d']]['e']

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$chain` | string | - |  |

**Return value**

- Type: `string`



---

[Back to the Index ⤴](README.md)

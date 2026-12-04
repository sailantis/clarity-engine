# Class: WarmupResult

**Full name:** [Clarity\Engine\WarmupResult](../../src/Engine/WarmupResult.php)

Outcome of a warmup run.

Warmup compiles templates ahead of the first request, so its result has to
answer one question for a deploy script: "may this release go live?" That is
`ok()`. Everything else is detail for the operator and for CI logs.

A template appears in exactly one of the three maps. Failures are kept as the
throwable so a caller can print the message, the template line and the stack
it chooses, rather than a string this class guessed at.

## Public Properties

- `public readonly` array `$written` · <small>[🗎](../../src/Engine/WarmupResult.php)</small>
- `public readonly` array `$unchanged` · <small>[🗎](../../src/Engine/WarmupResult.php)</small>
- `public readonly` array `$failed` · <small>[🗎](../../src/Engine/WarmupResult.php)</small>

## Public methods

### __construct() · <small>[🗎](../../src/Engine/WarmupResult.php#L22)</small>

`public function __construct(array $written = [], array $unchanged = [], array $failed = []): mixed`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$written` | array | `[]` | Template name => bytes written. |
| `$unchanged` | array | `[]` | Template name => bytes (file already current). |
| `$failed` | array | `[]` | Template name => the error it raised. |

**Return value**

- Type: `mixed`


---

### total() · <small>[🗎](../../src/Engine/WarmupResult.php#L30)</small>

`public function total(): int`

Total templates considered, whatever the outcome.

**Return value**

- Type: `int`


---

### ok() · <small>[🗎](../../src/Engine/WarmupResult.php#L36)</small>

`public function ok(): bool`

Whether every template compiled. A run with nothing to do is ok.

**Return value**

- Type: `bool`


---

### summary() · <small>[🗎](../../src/Engine/WarmupResult.php#L48)</small>

`public function summary(): string`

One human-readable line, for a deploy log or a CLI summary.

Deliberately does not enumerate failures: a caller printing to a terminal
wants them one per line, and a summary that inlined them would be unusable
past the first few.

**Return value**

- Type: `string`



---

[Back to the Index ⤴](README.md)

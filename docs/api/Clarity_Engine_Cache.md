# Class: Cache

**Full name:** [Clarity\Engine\Cache](../../src/Engine/Cache.php)

Cache for compiled Clarity template classes.

ONE FILE PER TEMPLATE, at `<bucket>/<hash>.php`, where the hash is a digest
of the template name (`templateHash()`). The file is a plain compiled
class: it declares the render body and, as static properties, everything
needed to decide whether it is still current — the compiler version, the
policy digest, the debug flag and the dependency revisions.

Keeping that metadata IN the class rather than beside it is what keeps this
cache small. A separate pointer record would duplicate state the class
already carries, and every duplicate needs its own read, its own write and
its own invalidation rule — three chances to disagree.

Recompiling an unchanged template does not rewrite the file: the bytes are
compared first, so the op_array shared by every worker is never discarded.
That is the whole of the OPcache optimisation, and it costs one comparison on
the COMPILE path with nothing added to the render path.

## Public methods

### templateHash() · <small>[🗎](../../src/Engine/Cache.php#L32)</small>

`public static function templateHash(string $templateName): string`

Return the 32-character `xxh128` digest used in cache paths.

A stable hash keeps the directory layout predictable for a given template
name. It is intended for cache naming, not adversarial collision
resistance.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`


---

### __construct() · <small>[🗎](../../src/Engine/Cache.php#L90)</small>

`public function __construct(string $path = ''): mixed`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | `''` |  |

**Return value**

- Type: `mixed`


---

### setPath() · <small>[🗎](../../src/Engine/Cache.php#L106)</small>

`public function setPath(string $path): static`

Change the cache directory at runtime.

Clearing the in-process registries is not optional: they memoise "what is
live for this template name", and a different directory is a different
world — the file there can hold a different class built from different
source. Leaving them populated made a newly registered directive appear to
be "already compiled", so the template was served from the old body.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | - |  |

**Return value**

- Type: `static`


---

### getPath() · <small>[🗎](../../src/Engine/Cache.php#L116)</small>

`public function getPath(): string`

**Return value**

- Type: `string`


---

### setRevalidateFreq() · <small>[🗎](../../src/Engine/Cache.php#L129)</small>

`public function setRevalidateFreq(int $seconds): static`

Set how many seconds a freshness verdict may be reused for.

See `$revalidateFreq`. 0 — the default — restores a per-render
filesystem check; a positive value bounds staleness by that many seconds.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$seconds` | int | - | Seconds; negative values are treated as 0. |

**Return value**

- Type: `static`


---

### getRevalidateFreq() · <small>[🗎](../../src/Engine/Cache.php#L139)</small>

`public function getRevalidateFreq(): int`

How many seconds a freshness verdict is reused for.

**Return value**

- Type: `int`


---

### isFresh() · <small>[🗎](../../src/Engine/Cache.php#L170)</small>

`public function isFresh(string $templateName, callable $revisionFor): bool`

Check whether a valid (non-stale) compiled file exists for the given
logical template name.

Freshness rules
---------------
1. A compiled class for this template name is known (either loaded in
   this process already, or loadable from the cache file).
2. The class was produced by the current compiler version. A change in
   Compiler::COMPILER_VERSION is a change in emitted semantics (e.g. the
   two-variable for loop binding (key, value) instead of (value, key)), so
   the template source may be unchanged while the compiled code is wrong.
3. Every entry in the class's $dependencies still has the same revision
   as recorded at compile time, as determined by calling $revisionFor.

On warm paths the class is already in memory; its static properties are
read directly. The only file access is the `is_file()` check before
`load()`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name (e.g. 'home', 'layouts/base'). |
| `$revisionFor` | callable | - | fn(string $name): int|string — returns the current<br>revision for a dependency name. The engine passes a<br>closure that calls the active TemplateLoader. |

**Return value**

- Type: `bool`


---

### load() · <small>[🗎](../../src/Engine/Cache.php#L229)</small>

`public function load(string $templateName): string|null`

Return the class name for a loaded (or loadable) compiled template.

If the template was loaded in this process already, returns from the
in-process registry with no I/O.  Otherwise requires the cache file (which
is OPcache-eligible) and registers the returned class name.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name. |

**Return value**

- Type: `string`|`null`
- Description: Null if no cache file exists.


---

### writeAndLoad() · <small>[🗎](../../src/Engine/Cache.php#L285)</small>

`public function writeAndLoad(string $templateName, Clarity\Engine\CompiledTemplate $compiled): string`

Write a compiled template to the cache, immediately require it, and
return the class name.

The file is written whenever it is missing, even if the class is already
declared: the same template compiled into a different cache directory
(two engines, a test harness, a rotated dir) must still have its body on
disk, or error mapping points at a path that does not exist there.

When the file exists with byte-identical content it is left completely
alone — no write, no `opcache_invalidate()`. That is the case worth
optimising: discarding a cached op_array is what adds it to
`wasted_shared_memory`, and a recompile that changed nothing (a
revalidateFreq miss, a dependency revision that did not alter the emitted
source, a comment-only edit) is common.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name. |
| `$compiled` | [CompiledTemplate](Clarity_Engine_CompiledTemplate.md) | - | Result from the compiler. |

**Return value**

- Type: `string`
- Description: The class name that is now live in memory.


---

### cacheFilePath() · <small>[🗎](../../src/Engine/Cache.php#L394)</small>

`public function cacheFilePath(string $templateName): string`

Compute the cache file path for a given logical template name.

Files are stored under a 2-character hex subdirectory derived from the
first two characters of the template name's hash. This limits the number
of files per directory to at most 256 buckets × N templates, keeping
directory listings manageable even for large applications.

Example: hash('xxh128', 'home') = 'a1b2…'  →  {cachePath}/a1/a1b2….php

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`


---

### invalidate() · <small>[🗎](../../src/Engine/Cache.php#L406)</small>

`public function invalidate(string $templateName): void`

Delete the cached file for the given template name (if it exists) and
remove it from the in-process registry.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `void`


---

### flush() · <small>[🗎](../../src/Engine/Cache.php#L432)</small>

`public function flush(): void`

Delete all cached files in the cache directory and clear the in-process
registry so stale class names do not prevent recompilation.

**Return value**

- Type: `void`


---

### getLoadedClassName() · <small>[🗎](../../src/Engine/Cache.php#L468)</small>

`public function getLoadedClassName(string $templateName): string|null`

Return the class name that is currently live in this process for the
given template name, or null if the template has not been loaded yet.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`|`null`


---

### getLoadedCodeFile() · <small>[🗎](../../src/Engine/Cache.php#L478)</small>

`public function getLoadedCodeFile(string $templateName): string|null`

Physical path of the compiled file that is live for a template, or null.

Error mapping compares a throwable's origin file against this.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`|`null`



---

[Back to the Index ⤴](README.md)

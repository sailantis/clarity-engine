# Class: Cache

**Full name:** [Clarity\Engine\Cache](../../src/Engine/Cache.php)

Cache for compiled Clarity template classes.

Each template has a `.ptr` file naming its current body and an immutable,
content-addressed PHP body (`<hash>-<digest>.php`). Reusing bodies avoids
rewriting files and invalidating shared OPcache entries.

Files remain the durable record; an optional [`PointerCache`](Clarity_Engine_PointerCache.md) (APCu) caches
pointer reads. The shared `Cache::$classNames` registry maps template names to
loaded classes for warm lookups.

## Public methods

### templateHash() · <small>[🗎](../../src/Engine/Cache.php#L25)</small>

`public static function templateHash(string $templateName): string`

Return the 32-character `xxh128` digest used in cache paths and class names.

A shared hash keeps pointer, body and class names consistent for cache
lookup and pruning. It is intended for cache naming, not adversarial
collision resistance.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`


---

### __construct() · <small>[🗎](../../src/Engine/Cache.php#L82)</small>

`public function __construct(string $path = ''): mixed`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | `''` |  |

**Return value**

- Type: `mixed`


---

### setPath() · <small>[🗎](../../src/Engine/Cache.php#L98)</small>

`public function setPath(string $path): static`

Change the cache directory at runtime.

Clearing the in-process registries is not optional: they memoise "what is
live for this template name", and a different directory is a different
world — a pointer there can name a different class built from different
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

### isFresh() · <small>[🗎](../../src/Engine/Cache.php#L169)</small>

`public function isFresh(string $templateName, callable $revisionFor): bool`

Check whether a valid (non-stale) cached file exists for the given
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

On warm paths the class is already in memory; the static properties are
read directly. The only file access is the `is_file()` check before `load()`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name (e.g. 'home', 'layouts/base'). |
| `$revisionFor` | callable | - | fn(string $name): int|string — returns the current<br>revision for a dependency name. The engine passes a<br>closure that calls the active TemplateLoader. |

**Return value**

- Type: `bool`


---

### load() · <small>[🗎](../../src/Engine/Cache.php#L222)</small>

`public function load(string $templateName): string|null`

Return the class name for a loaded (or loadable) compiled template.

If the template was loaded in this process already, returns from the
in-process registry with no I/O.  Otherwise reads the pointer, requires
the code file it names (which is content-addressed, and therefore
OPcache-eligible and never rewritten) and registers the result.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name. |

**Return value**

- Type: `string`|`null`
- Description: Null if no cache file exists.


---

### writeAndLoad() · <small>[🗎](../../src/Engine/Cache.php#L268)</small>

`public function writeAndLoad(string $templateName, Clarity\Engine\CompiledTemplate $compiled): string`

Write a compiled template to the cache, immediately require it, and
return the class name.

TWO FILES, ON PURPOSE.

The code goes to a content-addressed path
(`<template-hash>-<digest>.php`, see `templateHash()`),
and the small pointer file at `cacheFilePath()` says which digest is
current.  That split is what removes the OPcache waste this cache used to
produce: discarding a cached op_array is what adds it to
`wasted_shared_memory`, so the fix is to never rewrite — and never
`opcache_invalidate()` — a file whose content is still wanted.

 - Unchanged source recompiles to the same class name (the name is a
   digest of the emitted source), so the code file already exists and is
   left completely alone.  With a fixed path per template, the same
   recompile had to overwrite and invalidate it, discarding the op_array
   every live worker had just cached.
 - Changed source lands at a NEW path, so no cached entry is discarded:
   the new file is a new hash entry.  Old digests are simply unreferenced,
   and `prune()` deletes them.

`require` (not `require_once`) is still correct for a genuinely new file,
and is skipped entirely when the class is already declared — which is the
stampede case: N workers converging on the same source all see the same
digest and only the first writes.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name. |
| `$compiled` | [CompiledTemplate](Clarity_Engine_CompiledTemplate.md) | - | Result from the compiler. |

**Return value**

- Type: `string`
- Description: The class name that is now live in memory.


---

### cacheFilePath() · <small>[🗎](../../src/Engine/Cache.php#L375)</small>

`public function cacheFilePath(string $templateName): string`

The pointer file for a template: which content-addressed code file is
currently live.

Kept at the historical path (`<bucket>/<hash>.php`) so existing
deployments and `cache:clear` need no changes, but the file no longer
holds PHP: it is a serialized array read with `file_get_contents()` and
`unserialize()`, so a template cache hit never `include`s anything. A
file written by an older Clarity version holds a compiled class
definition instead; `readPointerFile()` rejects it as "no pointer"
and the template is simply recompiled.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`


---

### codeFilePath() · <small>[🗎](../../src/Engine/Cache.php#L388)</small>

`public function codeFilePath(string $templateName, string $className): string`

Path of the content-addressed code file for a compiled template.

The digest comes from the generated class name, which is itself derived
from the emitted source, so the path is a pure function of the file's
content.  A path can therefore never need rewriting: different content is a
different path.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |
| `$className` | string | - |  |

**Return value**

- Type: `string`


---

### usePointerCache() · <small>[🗎](../../src/Engine/Cache.php#L410)</small>

`public function usePointerCache(bool $enabled = true): static`

Install APCu based cache that sits in front of the pointer files.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$enabled` | bool | `true` | Whether to enable the pointer cache. |

**Return value**

- Type: `static`


---

### hasPointerCache() · <small>[🗎](../../src/Engine/Cache.php#L433)</small>

`public function hasPointerCache(): bool`

Whether an in-memory layer is installed AND able to store anything.

A configured-but-unusable backend (APCu compiled out, or `apc.enable_cli=0`
under CLI) reports false, because it cannot save a single read. Reporting
"enabled" there would hide a configuration mistake behind behaviour that
looks identical to working.

**Return value**

- Type: `bool`


---

### invalidate() · <small>[🗎](../../src/Engine/Cache.php#L657)</small>

`public function invalidate(string $templateName): void`

Delete the cached file for the given template name (if it exists) and
remove it from the in-process registry.

Only the POINTER is removed.  The content-addressed code file is left in
place: it may still be referenced by a template whose source has not
changed, and `prune()` collects unreferenced digests.  Deleting it
here would also mean invalidating an op_array that other workers share,
which is the cost this layout exists to avoid.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `void`


---

### flush() · <small>[🗎](../../src/Engine/Cache.php#L689)</small>

`public function flush(): void`

Delete all cached files in the cache directory and clear the in-process
registry so stale class names do not prevent recompilation.

The APCu namespace for this directory goes with them. It has to: `flush()`
deletes every pointer file, so any surviving entry names a file that no longer
exists, and the next read would resurrect it. This is deliberately done before
the early return on a missing directory — an entry can outlive the directory it
was namespaced to.

**Return value**

- Type: `void`


---

### prune() · <small>[🗎](../../src/Engine/Cache.php#L746)</small>

`public function prune(int $olderThanSeconds = 0): array`

Delete cache files that nothing references any more.

Three kinds, deliberately separate because each is recognised differently:

 1. **Superseded bodies** — `<hash>-<digest>.php` that no pointer names.
    Content addressing makes every recompile that changed something write a
    new file, so these accumulate.
 2. **Files from the previous layout** — `<hash(name)>.php`, which declared
    their class and returned its name. Every deployment predating pointers
    has these. Nothing in the new code looks at that path and no other rule
    here matches its shape, so without an explicit case they leak forever.
 3. **Pointers with no body** — the template recompiles over them, so they
    are left alone rather than deleted. Kept for the comment below because it
    is the one thing that looks like it should be cleaned and should not.

Nothing needs to happen immediately: an unreferenced file is inert, and
deleting one mid-flight could invalidate an op_array a worker is about to
require. This therefore runs as a maintenance task (`cache:prune`).

Deliberately conservative otherwise: a body is removed only when its name
matches the `<hash>-<digest>.php` shape AND no live pointer names it.
Anything unrecognised is left alone.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$olderThanSeconds` | int | `0` | Only remove files older than this. 0 = any age. |

**Return value**

- Type: `array`


---

### classNameFor() · <small>[🗎](../../src/Engine/Cache.php#L879)</small>

`public function classNameFor(string $templateName): string`

Return the base class-name prefix for a template name.

The full class name appends a digest of the emitted source, so it is
stable for unchanged source and different for changed source.  Use
`getLoadedClassName()` for the name that is actually live.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`


---

### getLoadedClassName() · <small>[🗎](../../src/Engine/Cache.php#L888)</small>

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

### getLoadedCodeFile() · <small>[🗎](../../src/Engine/Cache.php#L900)</small>

`public function getLoadedCodeFile(string $templateName): string|null`

Physical path of the code file that is live for a template, or null.

Error mapping compares a throwable's origin file against this: the compiled
body lives in a content-addressed file, not at `cacheFilePath()`
(which now holds only the pointer).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`|`null`



---

[Back to the Index ⤴](README.md)

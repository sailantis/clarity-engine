# Class: Cache

**Full name:** [Clarity\Engine\Cache](../../src/Engine/Cache.php)

Cache for compiled Clarity template classes.

Each template has one compiled PHP file at `<path>/<hash>.php`, where the
hash is derived from its name (`templateHash()`). The class stores its
compiler version, policy digest, debug flag, and dependency revisions.

Identical output is not rewritten, preserving the shared OPcache entry. The
comparison runs during compilation and adds no work to rendering.

## Public methods

### templateHash() · <small>[🗎](../../src/Engine/Cache.php#L21)</small>

`public static function templateHash(string $templateName): string`

Return the 16-character `xxh3` digest used in cache paths.

This stable hash is for cache naming, not collision resistance.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`


---

### __construct() · <small>[🗎](../../src/Engine/Cache.php#L57)</small>

`public function __construct(string $path = ''): mixed`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | `''` |  |

**Return value**

- Type: `mixed`


---

### setPath() · <small>[🗎](../../src/Engine/Cache.php#L67)</small>

`public function setPath(string $path): static`

Change the cache directory and clear per-template in-process state.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | - |  |

**Return value**

- Type: `static`


---

### getPath() · <small>[🗎](../../src/Engine/Cache.php#L75)</small>

`public function getPath(): string`

**Return value**

- Type: `string`


---

### setRevalidateFreq() · <small>[🗎](../../src/Engine/Cache.php#L87)</small>

`public function setRevalidateFreq(int $seconds): static`

Set how many seconds a fresh verdict may be reused.

A value of 0 checks the filesystem on every render.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$seconds` | int | - | Seconds; negative values are treated as 0. |

**Return value**

- Type: `static`


---

### getRevalidateFreq() · <small>[🗎](../../src/Engine/Cache.php#L97)</small>

`public function getRevalidateFreq(): int`

Number of seconds a fresh verdict is reused for.

**Return value**

- Type: `int`


---

### isFresh() · <small>[🗎](../../src/Engine/Cache.php#L113)</small>

`public function isFresh(string $templateName, callable $revisionFor): bool`

Check whether a compiled template exists, uses the current compiler version,
and has unchanged dependency revisions.

A positive verdict is reused for `$revalidateFreq` seconds when enabled.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name. |
| `$revisionFor` | callable | - | Returns the current revision for a dependency. |

**Return value**

- Type: `bool`


---

### load() · <small>[🗎](../../src/Engine/Cache.php#L172)</small>

`public function load(string $templateName): string|null`

Return the class name for a loaded or loadable compiled template.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name. |

**Return value**

- Type: `string`|`null`
- Description: Null if no cache file exists.


---

### writeAndLoad() · <small>[🗎](../../src/Engine/Cache.php#L204)</small>

`public function writeAndLoad(string $templateName, Clarity\Engine\CompiledTemplate $compiled): string`

Write the compiled template to disk and return its class name.

Write the file even if its class is already loaded, since another cache
directory may need its own copy. Leave identical content untouched to
preserve the OPcache entry.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name. |
| `$compiled` | [CompiledTemplate](Clarity_Engine_CompiledTemplate.md) | - | Result from the compiler. |

**Return value**

- Type: `string`
- Description: The class name that is now live in memory.


---

### write() · <small>[🗎](../../src/Engine/Cache.php#L244)</small>

`public function write(string $templateName, Clarity\Engine\CompiledTemplate $compiled): bool`

Write a compiled template to disk without loading its class.

This is the warmup path. `writeAndLoad()` `require`s the file so the
render path can instantiate the class immediately, but warming every
template in one process must not declare every one of their classes — a
large application would hold them all in memory for no reason.

The write is identical to the one `writeAndLoad()` performs: atomic
temp-and-rename, unchanged bytes left untouched so a shared OPcache entry
survives, and new files backdated past `opcache.file_update_protection`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - | Logical template name. |
| `$compiled` | [CompiledTemplate](Clarity_Engine_CompiledTemplate.md) | - | Result from the compiler. |

**Return value**

- Type: `bool`
- Description: True when the file was written, false when it was already current.


---

### cacheFilePath() · <small>[🗎](../../src/Engine/Cache.php#L333)</small>

`public function cacheFilePath(string $templateName): string`

Return the cache file path for a template.

The first two hash characters select one of up to 256 subdirectories.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`


---

### invalidate() · <small>[🗎](../../src/Engine/Cache.php#L343)</small>

`public function invalidate(string $templateName): void`

Delete a template's cache file and clear its in-process mappings.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `void`


---

### flush() · <small>[🗎](../../src/Engine/Cache.php#L366)</small>

`public function flush(): void`

Delete cached files and clear per-template in-process mappings.

**Return value**

- Type: `void`


---

### getLoadedClassName() · <small>[🗎](../../src/Engine/Cache.php#L403)</small>

`public function getLoadedClassName(string $templateName): string|null`

Return the loaded class name for a template, or null if it is not loaded.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`|`null`


---

### getLoadedCodeFile() · <small>[🗎](../../src/Engine/Cache.php#L413)</small>

`public function getLoadedCodeFile(string $templateName): string|null`

Return the loaded compiled file path for a template, or null.

Used to map errors to their template source.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `string`|`null`



---

[Back to the Index ⤴](README.md)

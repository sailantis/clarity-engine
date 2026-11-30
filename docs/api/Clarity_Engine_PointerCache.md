# Class: PointerCache

**Full name:** [Clarity\Engine\PointerCache](../../src/Engine/PointerCache.php)

APCu-backed.

Keys are prefixed with a digest of the cache directory. Under FPM every worker
shares one APCu segment, so without the prefix two engines in one process - a
test harness plus the application, or two tenants - would read each other's
pointers for the same template name.

Every failure is swallowed: APCu is an optimisation, and a fill or an eviction
that cannot happen only costs the next read. Nothing here may break a render.

## Public methods

### __construct() · <small>[🗎](../../src/Engine/PointerCache.php#L27)</small>

`public function __construct(string $path): mixed`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | - | The cache directory this cache belongs to (the namespace). |

**Return value**

- Type: `mixed`


---

### isAvailable() · <small>[🗎](../../src/Engine/PointerCache.php#L39)</small>

`public static function isAvailable(): bool`

Whether APCu can be used in this process at all.

**Return value**

- Type: `bool`


---

### get() · <small>[🗎](../../src/Engine/PointerCache.php#L46)</small>

`public function get(string $templateName): array|null`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `array`|`null`


---

### put() · <small>[🗎](../../src/Engine/PointerCache.php#L61)</small>

`public function put(string $templateName, array $pointer): void`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |
| `$pointer` | array | - |  |

**Return value**

- Type: `void`


---

### forget() · <small>[🗎](../../src/Engine/PointerCache.php#L74)</small>

`public function forget(string $templateName): void`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$templateName` | string | - |  |

**Return value**

- Type: `void`


---

### evict() · <small>[🗎](../../src/Engine/PointerCache.php#L95)</small>

`public static function evict(string $path, string $templateName): void`

Remove a template pointer directly from the shared APCu segment.

Static so callers can evict entries even without a cache instance.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | - | Cache directory namespace. |
| `$templateName` | string | - | Logical template name. |

**Return value**

- Type: `void`


---

### evictDirectory() · <small>[🗎](../../src/Engine/PointerCache.php#L115)</small>

`public static function evictDirectory(string $path): void`

Remove all APCu pointers for a cache directory after `Cache::flush()`.

The directory-specific prefix preserves isolation between caches.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | - | Cache directory to clear. |

**Return value**

- Type: `void`



---

[Back to the Index ⤴](README.md)

# Interface: TemplateLoader

**Full name:** [Clarity\Template\TemplateLoader](../../src/Template/TemplateLoader.php)

Abstraction over template sources.

A loader translates a logical template name (e.g. 'home', 'admin::dashboard',
'layouts/base') into a [`TemplateSource`](Clarity_Template_TemplateSource.md) containing the revision metadata
and, lazily, the raw source code.

Implementations:
 - [`FileLoader`](Clarity_Template_FileLoader.md)         — reads from the filesystem (default)
 - [`ArrayLoader`](Clarity_Template_ArrayLoader.md)        — serves templates from an in-memory array
 - [`StringLoader`](Clarity_Template_StringLoader.md)       — wraps a single hardcoded template string
 - [`CompositeLoader`](Clarity_Template_CompositeLoader.md)    — tries several loaders in order
 - [`DomainRouterLoader`](Clarity_Template_DomainRouterLoader.md) — routes `domain::name` to a per-domain loader

Custom loaders can read from databases, remote APIs, PHAR archives, and similar sources.

## Public methods

### load() · <small>[🗎](../../src/Template/TemplateLoader.php#L34)</small>

`public function load(string $name): Clarity\Template\TemplateSource|null`

Load a template by its logical name and return its source with revision metadata.

The revision ({@see \TemplateSource::$revision}) must be cheap to obtain, for example
a filemtime() call for file-based loaders. The source is fetched lazily through
[`TemplateSource::getCode()`](Clarity_Template_TemplateSource.md#getcode), and only when the engine needs to compile.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Logical template name, e.g. 'home', 'admin::dashboard',<br>'layouts/base'. Must not be empty. |

**Return value**

- Type: [TemplateSource](Clarity_Template_TemplateSource.md)|`null`
- Description: The template source, or null if this loader does not provide the template.

**Throws**

- RuntimeException  If the name is invalid for this loader or the lookup fails, e.g. for an unknown domain.


---

### getSubLoaders() · <small>[🗎](../../src/Template/TemplateLoader.php#L44)</small>

`public function getSubLoaders(): array`

Return the loaders wrapped by this loader.

The engine uses this to traverse loader hierarchies, for example to apply setExtension()
to every FileLoader beneath a DomainRouterLoader.

**Return value**

- Type: `array`
- Description: The wrapped loaders, or an empty array for a leaf loader.


---

### listTemplates() · <small>[🗎](../../src/Template/TemplateLoader.php#L63)</small>

`public function listTemplates(): iterable`

Every template name this loader can serve, as `load()` would accept it.

This exists for build-time warmup: compiling every template ahead of the first
request moves that cost out of the request path. It is the only way to reach
templates that are never rendered directly — a partial that is only ever
`{% include %}`d is inlined into its parent, so nothing else would name it.

Enumeration may do I/O (a directory walk), unlike the rest of the interface,
because it runs at deploy time rather than per request.

Names must round-trip: for every name yielded where the template exists,
`load($name)` must return it. Implementations may therefore skip files whose
names `load()` would reject.

**Return value**

- Type: `iterable`
- Description: Logical template names. May be lazy.



---

[Back to the Index ⤴](README.md)

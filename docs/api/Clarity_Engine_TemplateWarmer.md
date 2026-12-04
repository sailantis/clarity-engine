# Class: TemplateWarmer

**Full name:** [Clarity\Engine\TemplateWarmer](../../src/Engine/TemplateWarmer.php)

Compiles templates ahead of the first request, so deploy-time work is not
request-time work.

A cold request pays engine boot, compilation and a cache write. Doing it for
every template during deployment moves that cost out of the request path
entirely — the first request after a release then finds a warm cache and pays
only the freshness check.

Enumeration comes from the loader ([`TemplateLoader::listTemplates()`](Clarity_Template_TemplateLoader.md#listtemplates)),
not from a hand-written list, so a partial that is only ever `{% include %}`d is
warmed too: it is inlined into its parent and nothing else would name it.

Failures are per template. One broken template is reported and the run
continues, because a deploy script wants the complete list of what is wrong,
not just the first thing. Nothing is ever deleted: an existing cache file
survives a failed compile, so a deploy that fails can be rolled back simply by
not promoting it.

This compiles only; it never renders. A template that needs variables to render
still compiles fine, which is what makes warming a whole view directory
possible without inventing data for each one.

## Public methods

### __construct() · <small>[🗎](../../src/Engine/TemplateWarmer.php#L33)</small>

`public function __construct(Clarity\Engine\Compiler $compiler, Clarity\Engine\Cache $cache, Clarity\Template\TemplateLoader $loader): mixed`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$compiler` | [Compiler](Clarity_Engine_Compiler.md) | - |  |
| `$cache` | [Cache](Clarity_Engine_Cache.md) | - |  |
| `$loader` | [TemplateLoader](Clarity_Template_TemplateLoader.md) | - |  |

**Return value**

- Type: `mixed`


---

### warm() · <small>[🗎](../../src/Engine/TemplateWarmer.php#L47)</small>

`public function warm(iterable|null $names = null): Clarity\Engine\WarmupResult`

Compile every named template, or every template the loader enumerates.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$names` | iterable\|null | `null` | Template names, or null to use<br>[`TemplateLoader::listTemplates()`](Clarity_Template_TemplateLoader.md#listtemplates). |

**Return value**

- Type: [WarmupResult](Clarity_Engine_WarmupResult.md)



---

[Back to the Index ⤴](README.md)

<?php

namespace Clarity\Engine;

use Clarity\Engine\Compiler\BodyCompilerTrait;
use Clarity\Engine\Compiler\CodeBuilderTrait;
use Clarity\Engine\Compiler\CompilerCoreTrait;
use Clarity\Engine\Compiler\ControlFlowTrait;
use Clarity\Engine\Compiler\DirectiveSupportTrait;
use Clarity\Engine\Compiler\InheritanceTrait;
use Clarity\Engine\Compiler\PairedDirectiveTrait;
use Clarity\Template\TemplateLoader;
use Clarity\Engine\Registry;

/**
 * Compile Clarity template sources into PHP classes.
 *
 * Traits in `Clarity\Engine\Compiler\` implement the compiler stages. The
 * pipeline resolves inheritance and includes, tokenizes the source, generates
 * PHP, then adds the class metadata and source map.
 *
 * Each template becomes one class with its render method and freshness/error
 * mapping metadata. Engine-bound PHP variables use the `__c_` prefix to avoid
 * collisions with template variables. Source maps use the packed
 * {@see SourceMap} format to keep generated code compact.
 *
 * Metadata uses line comments to avoid retaining docblocks in OPcache; the
 * constructor and render method retain theirs.
 *
 * Rendering owns an output buffer. On failure, nested buffers are drained back
 * to the level it opened without closing caller buffers. No `finally` block is
 * used because success closes the buffer, and a template may close it early.
 */
class Compiler
{
    use CompilerCoreTrait;
    use DirectiveSupportTrait;
    use InheritanceTrait;
    use BodyCompilerTrait;
    use ControlFlowTrait;
    use CodeBuilderTrait;
    use PairedDirectiveTrait;


    /**
     * Reserved prefix for PHP variables bound by the engine, such as `__c_va`
     * and `__c_fn`. Other underscore patterns remain valid template variables.
     */
    public const INTERNAL_PREFIX = '__c_';

    private const SOURCE_MARKER_RE = '/^@source\s+([A-Za-z0-9+\/=]+)\s+(\d+)$/';

    /**
     * Placeholder replaced by `compile()` with the render body's first line in
     * cache-file coordinates, including the prepended `<?php` line.
     */
    private const BODY_LINE_PROPERTY = 'public static int $renderBodyLine = 0;';

    /**
     * Placeholder above the render body, removed once `compile()` knows its line.
     */
    private const BODY_LINE_TOKEN = '/* @@CLARITY_BODY_LINE@@ */';

    /**
     * Replaced by a fixed-width digest of the emitted source, allowing identical
     * output to reuse its class name.
     */
    private const CLASS_NAME_DIGEST_TOKEN = 'CLARITYDIGEST0';

    private Tokenizer $tokenizer;

    /** @var array<string, int|string> Template name to revision. */
    private array $dependencies = [];

    /** @var list<array{int,int,int}> Packed PHP-to-template line mappings. */
    private array $sourceMap = [];

    /** @var string[] Unique logical template names in order of appearance. */
    private array $sourceFiles = [];

    /** @var string[] Physical paths parallel to $sourceFiles; empty if unknown. */
    private array $sourcePaths = [];

    /** @var array<string,string> Logical template name to resolved path. */
    private array $resolvedPaths = [];

    /** @var array<string,int> Logical template name to $sourceFiles index. */
    private array $sourceFileIndex = [];

    /** Current generated PHP line. */
    private int $phpLine = 0;

    /** Loader used by the current compilation. */
    private ?TemplateLoader $loader = null;

    /**
     * Open loop state, including bindings to restore, nesting depth, header line,
     * and whether the loop has an `{% else %}` branch.
     * @var list<array{type:string, restore:array<string,array{var:string|null,dyn:bool}>, ifDepth:int, headerLine:int, hasElse:bool}>
     */
    private array $forStack = [];

    /**
     * Open `{% if %}` depth, used to associate branch tags with their block.
     * @see innermostLoopAtCurrentDepth()
     */
    private int $ifDepth = 0;

    /** Counter for generated for-else flags. */
    private int $forElseSeq = 0;

    /** Counter for `{% call %}` slot sentinels. */
    private int $slotSeq = 0;

    /**
     * `{% call %}` slots captured by `extractCallerBodies()`, keyed by sentinel.
     *
     * A slot is a macro call plus the body the caller supplied, which the macro
     * can render with `{% caller %}`.
     *
     * @var array<string, array{call:string, body:string, file:string, line:int}>
     */
    private array $callerSlots = [];

    /**
     * Open `{% autoescape %}` decisions, innermost last.
     *
     * A `null` entry means "no block was open", which is what the closer restores.
     *
     * @var list<bool|null>
     */
    private array $autoEscapeStack = [];

    /**
     * Open `{% switch %}` constructs, innermost last.
     *
     * `labels` counts `case`/`default` so a label-less switch can be reported at
     * its own line instead of failing inside PHP. `level` is the PHP `break` level
     * the switch occupies (see {@see Compiler::$breakLevel}), because `break N` and
     * `switch` share one numbering in PHP.
     *
     * @var list<array{labels:int, tplLine:int, level:int}>
     */
    private array $switchStack = [];

    /**
     * PHP `break`/`continue` levels emitted so far, in open order, innermost last.
     *
     * Every `foreach`/`for`/`switch` PHP statement the compiler emits pushes one
     * entry; `if` pushes none, because PHP does not number it. That makes the
     * entry's index the level PHP gives it, which is what `{% break 2 %}` has to
     * agree with: an emitted level deeper than this list is a PHP *compile* fatal
     * ("Cannot 'break' N levels"), so it can never be caught at render time.
     *
     * A loop's `{% else %}` branch closes its PHP loop before the branch body, and
     * that entry is popped here, so `{% break %}` there is refused by the same
     * check that refuses it outside a loop.
     *
     * `{% for … if cond %}` emits an extra `if (…):` which is NOT an entry: PHP
     * does not count `if`, so counting it would make every level off by one.
     *
     * @var list<string> 'for' | 'foreach' | 'switch'
     */
    private array $breakLevel = [];

    /**
     * Open `{% call … %}` constructs that supply a caller body, innermost last.
     *
     * A `{% call %}` with a body is a SLOT: the macro body is inlined, and where it
     * writes `{% caller %}` the caller's body is inlined instead. The entry holds
     * the body's source and the template it came from, so the body compiles in the
     * CALLER's scope (it is the caller's code) while seeing the macro's parameters.
     *
     * @var list<array{body:string, file:string, line:int}>
     */
    private array $callerStack = [];

    /**
     * True after emitting a loop header until its line is recorded.
     */
    private bool $forHeaderPending = false;

    /** Whether to emit debug-only assertions in generated code. */
    private bool $debugMode = false;

    /**
     * Rules governing what compiled templates may access.
     */
    private Policy $policy;

    /**
     * @var array<string, string> Locally bound template variables to PHP variables.
     * Unmapped names resolve through `$__c_va`.
     */
    private array $localVars = [];

    /**
     * Loop variables and macro parameters stored as PHP locals rather than in
     * `$__c_va`; `vars()` snapshots gather these explicitly.
     *
     * @var array<string, true>
     */
    private array $dynamicBindings = [];

    /**
     * Macros found in this compile pass; static includes may add definitions.
     * Defaults are kept as source and compiled at each call site because macro
     * bodies are inlined into the caller's scope.
     *
     * @var array<string, array{params: list<array{name: string, default: ?string}>, body: string}>
     */
    private array $macros = [];

    /**
     * Macro expansion stack, used for cycle detection.
     * @var list<string>
     */
    private array $macroExpansionStack = [];

    /**
     * Current escaping context, updated from text boundaries and context hints.
     */
    private string $context = 'html';

    /** @var string[] */
    private array $extendsStack = [];

    /** @var string[] */
    private array $compileStack = [];

    private ?string $mappedSourcePath = null;

    private int $mappedSourceLineBase = 1;

    private int $mappedMergedLineBase = 1;

    /**
     * Raw-PHP bodies extracted during pre-scan, keyed by their source sentinels.
     * The offset records the line distance from sentinel to body for source maps.
     *
     * @var array<string, array{body: string, offset: int}>
     */
    private array $phpBlockBodies = [];

    /**
     * Whether to seed PHP locals into the render scope for raw PHP.
     * Determined by `phpVariables` policy because included templates are inlined.
     */
    private bool $seedsScope = false;

    /** Counter for raw-PHP sentinels. */
    private int $phpBlockSeq = 0;

    private ?Registry $registry = null;

    public function __construct()
    {
        $this->tokenizer = new Tokenizer();
    }

    /**
     * A compiler with the default registry and policy.
     *
     * `ClarityEngine` builds its own compiler (`new Compiler()` plus the engine's
     * registry and policy) and never calls this, so this factory is for the
     * standalone use case — tests, scripts, and compile-time tooling.
     */
    public static function default(): static
    {
        $c = new static();
        $c->setRegistry(new Registry());
        $c->setPolicy(Policy::default());
        return $c;
    }

    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    public function setRegistry(Registry $registry): static
    {
        $this->registry = $registry;
        $this->tokenizer->setRegistry($registry);
        return $this;
    }

    public function setDebugMode(bool $debug): static
    {
        $this->debugMode = $debug;

        // Keep `dump()` and the `|> dump` probe aligned: debug mode enables both;
        // production prunes the function and makes the probe an identity.
        $this->tokenizer->setContextInjectedFunctions(['dump' => true, 'dd' => true]);
        $this->tokenizer->setPrunedFunctions($debug ? [] : ['dump' => true]);
        $this->tokenizer->setFilterProbes(['dump' => '__debug_probe']);

        return $this;
    }

    /**
     * Set the policy shared by the compiler and tokenizer.
     */
    public function setPolicy(Policy $policy): static
    {
        $this->policy = $policy;
        $this->tokenizer->setPolicy($policy);
        return $this;
    }

}

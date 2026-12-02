<?php

namespace Clarity\Engine\Compiler;

use Clarity\ClarityException;
use Clarity\Engine\Cache;
use Clarity\Engine\CompiledTemplate;
use Clarity\Template\TemplateLoader;

/**
 * Extracted from Clarity\Engine\Compiler to keep each file small. See that class for docs.
 */
trait CompilerCoreTrait
{

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Compile a template and return a CompiledTemplate value object.
     *
     * @param string         $templateName Logical template name (e.g. 'home', 'admin::dashboard').
     * @param TemplateLoader $loader       Loader used to fetch source for this template and its
     *                                    dependencies (extends parents, includes).
     * @throws ClarityException On compilation errors.
     */
    public function compile(string $templateName, TemplateLoader $loader): CompiledTemplate
    {
        $this->loader           = $loader;
        $this->dependencies     = [];
        $this->sourceMap        = [];
        $this->sourceFiles      = [];
        $this->sourcePaths      = [];
        $this->resolvedPaths    = [];
        $this->sourceFileIndex  = [];
        $this->phpLine          = 0;
        $this->forStack         = [];
        $this->ifDepth          = 0;
        $this->forElseSeq       = 0;
        $this->forHeaderPending = false;
        $this->breakLevel       = [];
        $this->localVars        = [];
        $this->tokenizer->setLocalVars([]);
        $this->dynamicBindings  = [];
        $this->tokenizer->setDynamicBindings([]);
        $this->macros              = [];
        $this->macroExpansionStack = [];
        $this->context             = 'html';
        $this->tokenizer->setEscapeContext('html');
        $this->extendsStack         = [];
        $this->compileStack         = [];
        $this->resetDirectiveStack();
        // Construct stacks must not survive a compile. The engine reuses one
        // Compiler instance, and an aborted compile (a template error part-way
        // through a switch, autoescape or call) would otherwise leave its stack
        // behind and misreport the NEXT compile — including making unrelated
        // `{% break %}` levels look deeper than they are.
        $this->switchStack     = [];
        $this->autoEscapeStack = [];
        $this->callerStack     = [];
        $this->callerSlots     = [];
        $this->slotSeq         = 0;
        $this->tagMaps         = [];
        $this->mappedSourcePath     = null;
        $this->mappedSourceLineBase = 1;
        $this->mappedMergedLineBase = 1;
        // Raw-PHP sentinels are per-compilation: a body from an earlier template
        // must never be resolvable out of a later one's source.
        $this->phpBlockBodies = [];
        $this->phpBlockSeq    = 0;

        // The `phpVariables` rule seeds the render scope into PHP locals
        // (see $seedsScope).  Decided from the POLICY, not per template, so an
        // inlined include can never read locals its host body did not seed.
        // Applied before any expression is compiled, because it changes every
        // chain root.
        $this->seedsScope = $this->policy->allows('phpVariables');
        $this->tokenizer->setLocalRoots($this->seedsScope);

        // Directive tables are mutable and registration order is not fixed, so the
        // pairing declarations can only be cross-checked once per compile.  This
        // catches a close without its opener (or vice versa) before any template runs.
        $this->registry->assertPairingConsistency();

        try {
            $source = $this->readWithDep($templateName);
        } catch (\RuntimeException $e) {
            throw new ClarityException($e->getMessage(), $templateName);
        }

        // Block structure is validated on the whole template, before inheritance
        // starts cutting it up, so every diagnostic points at the author's line.
        $this->withLocation(
            function () use ($source, $templateName): void {
                $this->assertBlockStructure($source, $templateName);
            },
            $templateName,
            0
        );

        // Resolve extends before anything else. The pre-scan now scans tags, and
        // an unclosed tag is a SCANNING error that carries a line but no template
        // name, so this is wrapped to attach the template like every other step.
        $source = $this->withLocation(
            fn() => $this->resolveExtends($source, $templateName),
            $templateName,
            0
        );

        // Pre-scan: macro definitions first, because a macro body may contain a
        // `{% call %}` with a caller body. `extractCallerBodies()` then captures
        // slot bodies against the full macro table.
        $this->withLocation(
            function () use (&$source, $templateName): void {
                $this->extractMacros($source, $templateName);
            },
            $templateName,
            0
        );

        $this->withLocation(
            function () use (&$source, $templateName): void {
                $this->extractCallerBodies($source, $templateName);
            },
            $templateName,
            0
        );

        // The class name includes a digest of the complete emitted source.
        // Resolving it after code generation makes unchanged compiles reuse the
        // same class and cache body. Use the template hash shared with {@see Cache}
        // so paths and pruning identify the corresponding body.
        $className = '__Clarity_' . Cache::templateHash($templateName) . '_' . self::CLASS_NAME_DIGEST_TOKEN;

        // Compile the render body
        $body = $this->compileSource($source, $templateName);

        // A construct left open at the end of the merged body can never be closed
        // later: the close would have to live in an include, which is a separate
        // unit.  Reported here at the opener's own line.
        $this->assertDirectiveStackClosed();

        // Build the complete class code (no leading <?php – Cache adds it)
        $code = $this->buildClass($className, $body);

        // Resolve the line at which the compiled render body starts and bake it
        // into the class.  Knowing this offset up-front lets the engine map a
        // runtime error line to a template line with zero file I/O: it only has
        // to read `$className::$renderBodyLine` (a plain static read).
        //
        // The offsets are expressed in *cache-file* coordinates: Cache::writeAndLoad()
        // prepends "<?php\n" to $code, shifting every line by one, and the marker
        // sits directly above the first compiled statement.
        $bodyMarkerLine = $this->findBodyMarkerLine($code);
        $renderBodyLine = $bodyMarkerLine === 0 ? 0 : $bodyMarkerLine + 2;

        $code = \str_replace(
            [
                self::BODY_LINE_TOKEN,
                self::BODY_LINE_PROPERTY,
            ],
            [
                '',
                'public static int $renderBodyLine = ' . $renderBodyLine . ';',
            ],
            $code
        );

        // Resolve the class-name digest LAST, so it covers every byte that will
        // be written.  The name is not part of its own input: the placeholder
        // stands in for it while hashing, which is why the placeholder does not
        // appear in the digests of finished templates.
        $className = \str_replace(
            self::CLASS_NAME_DIGEST_TOKEN,
            self::contentDigest($code),
            $className
        );

        $code = \str_replace(self::CLASS_NAME_DIGEST_TOKEN, self::contentDigest($code), $code);

        return new CompiledTemplate(
            className: $className,
            code: $code,
            sourceMap: $this->sourceMap,
            dependencies: $this->dependencies,
            sourceFiles: $this->sourceFiles,
            renderBodyLine: $renderBodyLine,
            sourcePaths: $this->sourcePaths,
        );
    }

    /**
     * Digest of the emitted source, as used in the generated class name.
     *
     * Taken over the code WITH the placeholder still in place, so the value does
     * not depend on itself. Stable for a given (template, policy, compiler)
     * triple, which is what allows an unchanged recompile to reuse the file it
     * already wrote instead of declaring a new class.
     */
    private static function contentDigest(string $code): string
    {
        return \hash('xxh3', $code);
    }

    /**
     * Append PHP code line(s) to the output and update the source map.
     *
     * The source map stores compact ranges: a new entry is only appended when
     * the (file, templateLine) pair changes from the previous entry, so a range
     * implicitly covers all PHP lines up to the start of the next entry.
     *
     * @param array  $lines   The accumulated render-body lines (mutated).
     * @param string $php     The PHP code to append (may contain newlines).
     * @param int    $tplLine The corresponding template source line.
     * @param string $file    Absolute path of the source template file.
     */
    private function addPhpLines(array &$lines, string $php, int $tplLine, string $file): void
    {
        if (!isset($this->sourceFileIndex[$file])) {
            $this->sourceFileIndex[$file] = \count($this->sourceFiles);
            $this->sourceFiles[]          = $file;
            // The physical path (when the loader named one) travels WITH the
            // source, so it is recorded here beside the name — same index, no
            // second lookup, and it survives into the compiled class.
            $this->sourcePaths[]          = $this->resolvedPaths[$file] ?? '';
        }
        $fileIdx = $this->sourceFileIndex[$file];

        foreach (explode("\n", $php) as $codeLine) {
            $this->phpLine++;
            // Emit a new range only when (fileIndex, tplLine) changes from the last entry.
            $last = end($this->sourceMap);
            if ($last === false || $last[1] !== $fileIdx || $last[2] !== $tplLine) {
                $this->sourceMap[] = [$this->phpLine, $fileIdx, $tplLine];
            }
            $lines[] = $codeLine;
        }
    }

    /**
     * Append a raw-PHP tag, mapping each of its lines to its OWN template line.
     *
     * A raw tag is the one construct whose compiled lines and template lines run
     * in lockstep, so an exact one-to-one mapping is both possible and worth the
     * extra source-map ranges: a runtime error inside the tag then points at the
     * offending template line instead of at the tag itself.
     *
     * @param array  $lines        The accumulated render-body lines (mutated).
     * @param string $php          Verbatim PHP body.
     * @param int    $startTplLine Template line of the body's first line.
     * @param string $file         Absolute path of the owning template.
     */
    private function addPhpBlockLines(array &$lines, string $php, int $startTplLine, string $file): void
    {
        foreach (\explode("\n", $php) as $index => $codeLine) {
            $this->addPhpLines($lines, $codeLine, $startTplLine + $index, $file);
        }
    }

    /**
     * Run a compile step and fill in any template location it failed to attach.
     *
     * A {@see ClarityException} carries three fields — name, line and path — and
     * `getFile()` / `getLine()` are relocated onto them so a compile failure names
     * the template instead of the engine frame that raised it. The tokenizer is
     * constructed without a template: it has no `sourcePath`, so it cannot supply
     * any of the three, and it throws on the author's own mistakes (an unregistered
     * filter, a malformed expression) — precisely the failures that must point at
     * the author's line. The compiler is the only layer that knows where the
     * fragment came from, so calls that cross into the tokenizer, and the loader
     * read of an inlined template, go through here.
     *
     * Only MISSING fields are filled: an exception that already names a template
     * came from a nested compile (an inlined macro or include) whose location is
     * the more precise one, and is rethrown untouched.
     *
     * The original throw is kept as `$previous`, so a rethrow loses no detail.
     *
     * @template T
     * @param callable():T $step
     * @return T
     */
    private function withLocation(callable $step, string $sourcePath, int $tplLine)
    {
        try {
            return $step();
        } catch (ClarityException $e) {
            if ($e->templateName !== '' || $e->templatePath !== '') {
                throw $e;
            }

            throw new ClarityException(
                $e->getMessage(),
                $sourcePath,
                $tplLine ?: $e->templateLine,
                $this->templatePath($sourcePath),
                $e
            );
        }
    }

    private function annotateSourceRegion(string $source, string $sourceName, int $startLine): string
    {
        if ($source === '') {
            return '';
        }

        return $this->buildSourceMarker($sourceName, $startLine) . $source;
    }

    private function buildResumeMarker(string $source, string $fallbackSourceName, int $offset): string
    {
        [$sourceName, $sourceLine] = $this->resolveSourceOriginAtOffset($source, $fallbackSourceName, $offset);
        return $this->buildSourceMarker($sourceName, $sourceLine);
    }

    private function buildSourceMarker(string $sourceName, int $startLine): string
    {
        return '{# @source ' . base64_encode($sourceName) . ' ' . $startLine . ' #}';
    }

    private function resolveSourceOriginAtOffset(string $source, string $fallbackSourceName, int $offset): array
    {
        $offset     = max(0, min($offset, strlen($source)));
        $mergedLine = $this->sourceLineAtOffset($source, $offset);

        $activeSourceName = $fallbackSourceName;
        $activeSourceLine = 1;
        $activeMergedLine = 1;

        if (preg_match_all('/\{#\s*@source\s+([A-Za-z0-9+\/=]+)\s+(\d+)\s*#\}/', $source, $matches, PREG_OFFSET_CAPTURE)) {
            $matchCount = count($matches[0]);
            for ($index = 0; $index < $matchCount; $index++) {
                $matchOffset = $matches[0][$index][1];
                if ($matchOffset > $offset) {
                    break;
                }

                $decoded = base64_decode($matches[1][$index][0], true);
                if ($decoded === false || $decoded === '') {
                    continue;
                }

                $activeSourceName = $decoded;
                $activeSourceLine = (int) $matches[2][$index][0];
                $activeMergedLine = $this->sourceLineAtOffset($source, $matchOffset);
            }
        }

        return [$activeSourceName, $activeSourceLine + max(0, $mergedLine - $activeMergedLine)];
    }

    /**
     * Resolve the logical template name and 1-based line a compile error should
     * point at, for the compilation unit currently being processed.
     *
     * The current unit is the top of $compileStack: the root template, an
     * included template, or `<owner>#macro#<name>` for a macro body.
     *
     * The mapping cursor ($mappedSourcePath and its companions) only describes
     * the merged top-level source.  A macro body is compiled as its own unit and
     * its line numbers are relative to the macro definition, so there the cursor
     * would name an unrelated file and line: fall back to the macro's own logical
     * name and the unit-relative line instead.
     *
     * @return array{0: string, 1: int}
     */
    private function resolveCurrentLocation(?int $tplLine): array
    {
        $sourceName = $this->compileStack === [] ? '' : \end($this->compileStack);
        $macroAt    = \strpos($sourceName, '#macro#');

        if ($macroAt !== false) {
            return [\substr($sourceName, 0, $macroAt), $tplLine ?? 0];
        }

        if ($tplLine === null) {
            return [$sourceName, 0];
        }

        return $this->resolveSegmentSource($sourceName, $tplLine);
    }

    private function resolveSegmentSource(string $defaultSourcePath, int $tplLine): array
    {
        if ($this->mappedSourcePath === null) {
            return [$defaultSourcePath, $tplLine];
        }

        return [
            $this->mappedSourcePath,
            $this->mappedSourceLineBase + max(0, $tplLine - $this->mappedMergedLineBase),
        ];
    }

    private function sourceLineAtOffset(string $source, int $offset): int
    {
        $offset = max(0, min($offset, strlen($source)));
        return 1 + substr_count(substr($source, 0, $offset), "\n");
    }

    /**
     * Resolve a logical template reference to a normalized logical name.
     *
     * This is where namespace logic and extension stripping would go if we
     * supported those features.  For now, we just trim whitespace and validate
     * that the name contains only safe characters.
     *
     * @param string $ref         The raw template reference (e.g. from an extends/include tag).
     * @param string $currentName The logical name of the template containing this reference (for error messages).
     * @return string Normalized logical name to use for loader lookup.
     */
    private function resolveLogicalName(string $ref, string $currentName): string
    {
        $ref = trim($ref);

        if ($ref === '') {
            throw new ClarityException("Template reference must not be empty.", $currentName);
        }

        // Allow only safe characters: letters, digits, underscores, hyphens, dots, slashes, and ::
        if (!preg_match('/^[\w.\-\/:]+$/u', $ref)) {
            throw new ClarityException(
                "Template reference '{$ref}' contains invalid characters.",
                $currentName
            );
        }

        return $ref; // no normalization, no namespace logic
    }

    /**
     * Load a template's source via the active loader and record revision as a dependency.
     *
     * @param string $name Logical template name.
     */
    private function readWithDep(string $name): string
    {
        $src = $this->loader->load($name);
        if ($src === null) {
            throw new ClarityException("Template '{$name}' not found by loader.");
        }
        $this->dependencies[$name] = $src->revision;

        // The loader is the authority on where this came from.  Captured now
        // because the source is gone once compilation ends, and the path is
        // needed for both the source map (error reporting) and the exception
        // raised by a compile failure in a template read before this point.
        if ($src->path !== null) {
            $this->resolvedPaths[$name] = $src->path;
        }

        return $src->getCode();
    }

    /**
     * Locate the line holding the body-base marker in the generated class code.
     *
     * The result is in *code* coordinates (no leading "<?php").  compile() adds
     * +1 for the line below the marker and +1 more for the "<?php" that
     * Cache::writeAndLoad() prepends, which is how $renderBodyLine is derived.
     *
     * @param string $code Generated class code (without leading "<?php").
     * @return int 1-based line of the marker, or 0 when not found.
     */
    private function findBodyMarkerLine(string $code): int
    {
        $offset = \strpos($code, self::BODY_LINE_TOKEN);
        if ($offset === false || $offset === 0) {
            return 0;
        }

        return \substr_count($code, "\n", 0, $offset) + 1;
    }
}

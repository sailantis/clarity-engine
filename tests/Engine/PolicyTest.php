<?php
namespace Clarity\Tests\Engine;

use Clarity\ClarityException;
use Clarity\Engine\Policy;
use Clarity\Tests\BaseTestCase;
use Clarity\Tests\TestClarityEngine;

/**
 * The policy object itself: presets, rules, allowlists, digests.
 *
 * These are pure-object tests — nothing is compiled — because the properties
 * that matter here are ones the compiler depends on and cannot repair: that two
 * allowlists in a different order fingerprint the same, that a change to any
 * single entry fingerprints differently, and that a round trip through config
 * survives.
 */
class PolicyTest extends BaseTestCase
{
    // =========================================================================
    // Presets
    // =========================================================================

    public function testRestrictedIsTheDefaultShape(): void
    {
        // The shape is what matters here: every rule off except the four that do
        // not reach PHP. `variableVariables` is on because denying it would achieve
        // nothing (see the Policy docblock); `strictTypes` and `strictVariables` are
        // on because a mistake reported is better than a mistake hidden, and
        // neither grants a construct; `escapeHtml` is on because a sandboxed
        // template must never emit unescaped data. Compared order-insensitively —
        // the preset's insertion order is not part of the contract.
        $rules = Policy::restricted()->rules();

        $expected = \array_fill_keys(Policy::RULES, false);
        $expected['variableVariables'] = true;
        $expected['strictTypes'] = true;
        $expected['strictVariables'] = true;
        $expected['escapeHtml'] = true;

        \ksort($expected);
        \ksort($rules);

        $this->assertSame($expected, $rules);
    }

    public function testOpenGrantsEveryRuleAndNoAllowlist(): void
    {
        $policy = Policy::unrestricted();

        foreach (Policy::RULES as $rule) {
            $this->assertTrue($policy->allows($rule), "{$rule} must be on");
        }
        $this->assertFalse($policy->restrictsFunctions());
        $this->assertFalse($policy->restrictsFilters());
    }

    public function testTrustedGrantsMethodCallsAndSuperglobalsButNoRawPhpOrConstruction(): void
    {
        $policy = Policy::trusted();

        // What trusted() keeps: object function access, bare PHP function calls
        // and the constructs PHP authored templates normally use.
        $this->assertTrue($policy->allows('phpFunctions'));
        $this->assertTrue($policy->allows('methodCalls'));
        $this->assertTrue($policy->allows('superglobals'));
        $this->assertTrue($policy->allows('phpVariables'));

        // What it withholds: raw php blocks, and the two rules that let a
        // template name a class of its own. Constructing an arbitrary class is a
        // different order of trust from calling a method on an object the
        // application already passed in.
        $this->assertFalse($policy->allows('rawPhp'));
        $this->assertFalse($policy->allows('newExpressions'));
        $this->assertFalse($policy->allows('staticCalls'));

        // And what it keeps despite that: `strictTypes` grants no construct and
        // names no class, so it is not one of the two things this preset
        // withholds — a trusted template is held to the types it declares.
        $this->assertTrue($policy->allows('strictTypes'));
    }

    public function testAnEngineWithNoConfigurationIsSandboxed(): void
    {
        $engine = new TestClarityEngine([
            'viewPath'  => \Clarity\Tests\TestEnvironment::viewDir(),
            'cachePath' => \Clarity\Tests\TestEnvironment::cacheDir(),
            'extension' => 'clarity.html',
        ]);

        $this->assertTrue($engine->isSandboxed());
        $this->assertSame(Policy::restricted()->digest(), $engine->getPolicy()->digest());
    }

    public function testTheConfiguredPolicyActuallyReachesTheEngine(): void
    {
        // The constructor used to install the default AFTER reading the config,
        // which silently discarded whatever was configured.
        $engine = TestClarityEngine::withPolicy(Policy::unrestricted());

        $this->assertTrue($engine->getPolicy()->isUnrestricted());
        $this->assertFalse($engine->isSandboxed());
    }

    // =========================================================================
    // Rules
    // =========================================================================

    public function testRulesAreFluentAndAccumulate(): void
    {
        $policy = Policy::default()
            ->allowRule('methodCalls')
            ->allowRule('superglobals');

        $this->assertTrue($policy->allows('methodCalls'));
        $this->assertTrue($policy->allows('superglobals'));
        $this->assertFalse($policy->allows('rawPhp'));
    }

    public function testDenyWinsOverAllow(): void
    {
        $policy = Policy::unrestricted()->denyRule('rawPhp');

        $this->assertFalse($policy->allows('rawPhp'));
        $this->assertTrue($policy->allows('methodCalls'));
    }

    public function testAnUnknownRuleIsRefused(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessageMatches('/Unknown policy rule/');
        Policy::default()->allowRule('teleportation');
    }

    // =========================================================================
    // Allowlists
    // =========================================================================

    public function testAnEmptyAllowlistIsNotARestriction(): void
    {
        // The rule that makes Policy::unrestricted() the engine's old PHP mode exactly.
        $this->assertFalse(Policy::unrestricted()->restrictsFunctions());
        $this->assertTrue(Policy::unrestricted()->allowsFunction('anything_at_all'));
        $this->assertTrue(Policy::restricted()->allowsFunction('anything_at_all'));
    }

    public function testANonEmptyAllowlistIsTheCompleteSet(): void
    {
        $policy = Policy::restricted()->allowFunctions('strtoupper', 'count');

        $this->assertTrue($policy->restrictsFunctions());
        $this->assertTrue($policy->allowsFunction('strtoupper'));
        $this->assertTrue($policy->allowsFunction('count'));
        $this->assertFalse($policy->allowsFunction('strrev'));
    }

    public function testFunctionNamesAreCaseInsensitiveAndNamespaceAware(): void
    {
        $policy = Policy::restricted()->allowFunctions('Strtoupper');

        $this->assertTrue($policy->allowsFunction('strtoupper'));
        $this->assertTrue($policy->allowsFunction('\\strtoupper'));
        $this->assertTrue($policy->allowsFunction('STRTOUPPER'));
    }

    public function testFiltersHaveTheirOwnAllowlist(): void
    {
        $policy = Policy::restricted()->allowFilters('markdown');

        $this->assertTrue($policy->allowsFilter('markdown'));
        $this->assertFalse($policy->allowsFilter('markdown_extra'));
        // The function list is untouched by a filter grant.
        $this->assertFalse($policy->restrictsFunctions());
    }

    public function testDenyWinsOverAnAllowlistEntry(): void
    {
        $policy = Policy::restricted()
            ->allowFunctions('strrev')
            ->denyFunctions('strrev');

        $this->assertTrue($policy->deniesFunction('strrev'));
        $this->assertSame(['strrev'], $policy->deniedFunctions());
    }

    public function testDenyFunctionsDoesNotGrantPhpAccess(): void
    {
        // `denyFunctions()` is a NARROWING grant: it removes names from what is
        // reachable, so it cannot be the thing that makes PHP reachable. A
        // sandbox plus a deny list is still a sandbox — otherwise the API would
        // read as if denying a function granted every other one.
        $policy = Policy::restricted()->denyFunctions('exec', 'system');

        $this->assertFalse($policy->allows('phpFunctions'));
        $this->assertFalse($policy->allowsPhp());
        $this->assertTrue($policy->isSandboxed());
    }

    public function testAnEmptyAllowFunctionsCallIsANoOp(): void
    {
        // `allowFunctions()` turns the `phpFunctions` rule on as it grants, so an
        // EMPTY call has to do nothing: an empty allowlist is UNRESTRICTED, and a
        // no-argument call turning the rule on would grant every PHP function.
        $policy = Policy::restricted()->allowFunctions();

        $this->assertFalse($policy->allows('phpFunctions'));
        $this->assertFalse($policy->allowsPhp());
        $this->assertTrue($policy->isSandboxed());
        $this->assertFalse($policy->restrictsFunctions());
    }

    public function testAnAllowlistDoesNotByItselfMakePhpReachable(): void
    {
        // A FILTER allowlist narrows what may be called; it does not open a door.
        // Function filtering is only consulted where a construct reaches PHP in
        // the first place, and `restricted()` has none on, so a lone filter
        // allowlist stays sandboxed.
        $this->assertFalse(Policy::restricted()->allowFilters('markdown')->allowsPhp());
        $this->assertFalse(Policy::restricted()->allowsPhp());

        // A FUNCTION allowlist is the exception: a PHP function call is the
        // construct the `phpFunctions` rule names, so granting the name turns the
        // rule on as well. It is still an allowlist, so only the listed names
        // resolve.
        $granted = Policy::restricted()->allowFunctions('count');
        $this->assertTrue($granted->allows('phpFunctions'));
        $this->assertTrue($granted->allowsPhp());
        $this->assertTrue($granted->allowsFunction('count'));
        $this->assertFalse($granted->allowsFunction('strrev'));
    }

    // =========================================================================
    // Config round trip
    // =========================================================================

    public function testArrayFormRoundTrips(): void
    {
        $policy = Policy::default()
            ->allowRule('methodCalls')
            ->allowFunctions('strtoupper', 'count')
            ->allowFilters('markdown')
            ->denyFunctions('exec');

        $restored = Policy::fromArray($policy->toArray());

        $this->assertSame($policy->digest(), $restored->digest());
        $this->assertSame($policy->toArray(), $restored->toArray());
    }

    public function testFromArrayStartsFromTheSandboxedPreset(): void
    {
        $policy = Policy::fromArray(['rules' => ['rawPhp' => true]]);

        $this->assertTrue($policy->allows('rawPhp'));
        $this->assertTrue($policy->allows('variableVariables'));
        $this->assertFalse($policy->allows('methodCalls'));
    }

    public function testFromArrayRefusesUnknownKeys(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessageMatches('/Unknown policy key/');
        Policy::fromArray(['bogusKey' => []]);
    }

    public function testFromArrayRefusesUnknownRules(): void
    {
        $this->expectException(ClarityException::class);
        $this->expectExceptionMessageMatches('/Unknown policy rule/');
        Policy::fromArray(['rules' => ['teleportation' => true]]);
    }

    public function testAnEngineAcceptsTheArrayForm(): void
    {
        $engine = TestClarityEngine::withPolicy(['rules' => ['rawPhp' => true]]);

        $this->assertTrue($engine->getPolicy()->allows('rawPhp'));
    }

    // =========================================================================
    // Digest
    // =========================================================================

    public function testDigestIgnoresInsertionOrder(): void
    {
        $a = Policy::default()->allowFunctions('b', 'a', 'c');
        $b = Policy::default()->allowFunctions('c', 'a', 'b');

        $this->assertSame($a->digest(), $b->digest());
    }

    public function testDigestChangesWhenAnySingleEntryChanges(): void
    {
        // The digest is what recompiles a template, so a change it cannot see is
        // a change the cache would serve stale.
        $base = Policy::default()->allowFunctions('a', 'b');

        $this->assertNotSame($base->digest(), Policy::default()->allowFunctions('a', 'b', 'c')->digest());
        $this->assertNotSame($base->digest(), Policy::default()->allowFunctions('a', 'z')->digest());
        $this->assertNotSame($base->digest(), Policy::default()->allowRule('methodCalls')->digest());
        $this->assertNotSame($base->digest(), Policy::default()->allowFunctions('a', 'b')->denyFunctions('a')->digest());
        $this->assertNotSame($base->digest(), Policy::restricted()->digest());
    }

    public function testEveryRuleContributesToTheDigest(): void
    {
        // One assertion per rule, so a forgotten field in digest() fails
        // here rather than as a stale compiled template in production.
        $seen = [];
        foreach (Policy::RULES as $rule) {
            $flipped = Policy::unrestricted()->denyRule($rule);
            $this->assertNotSame(
                Policy::unrestricted()->digest(),
                $flipped->digest(),
                "flipping '{$rule}' must change the digest"
            );
            $seen[$flipped->digest()] = true;
        }
        $this->assertCount(\count(Policy::RULES), $seen);
    }

    public function testTheDigestIsShortAndOpaque(): void
    {
        $digest = Policy::unrestricted()->digest();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $digest);
    }

    /**
     * The digest is memoized, and every mutator must drop the memo.
     *
     * The digest is compared against the one baked into every compiled class on
     * every template load, so it is asked for once per template per request and
     * building it (a canonical string over every rule and allowlist plus an
     * FNV-1a pass) is measurable next to the render it precedes. It is safe to
     * cache only because a policy can change in exactly one way — through its
     * own fluent mutators — so this asserts each of them invalidates the memo.
     * A missed one would serve stale compiled templates indefinitely, which is
     * the worst possible failure for this cache.
     */
    public function testEveryMutatorInvalidatesTheMemoizedDigest(): void
    {
        $mutators = [
            'allowRule'      => [fn() => Policy::restricted(), fn(Policy $p) => $p->allowRule('methodCalls')],
            'denyRule'       => [fn() => Policy::unrestricted(), fn(Policy $p) => $p->denyRule('phpFunctions')],
            'allowFunctions' => [fn() => Policy::restricted(), fn(Policy $p) => $p->allowFunctions('count')],
            'allowFilters'   => [fn() => Policy::restricted(), fn(Policy $p) => $p->allowFilters('upper')],
            'denyFunctions'  => [fn() => Policy::restricted(), fn(Policy $p) => $p->denyFunctions('exec')],
        ];

        // Every mutator in the list must actually exist, so a rename cannot make
        // this test vacuously pass.
        foreach (array_keys($mutators) as $method) {
            $this->assertTrue(method_exists(Policy::class, $method), "Policy::{$method}() must exist");
        }

        foreach ($mutators as $name => [$base, $mutate]) {
            // Each base leaves the mutation genuinely state-changing, so the
            // assertion fails if the memo is not dropped rather than passing on
            // an unchanged digest.
            $policy = $base();
            $before = $policy->digest();

            $mutate($policy);

            $this->assertNotSame(
                $before,
                $policy->digest(),
                "{$name}() must invalidate the memoized digest"
            );
            $this->assertSame(
                $policy->digest(),
                $policy->digest(),
                "{$name}() must leave a stable digest afterwards"
            );
        }
    }

    // =========================================================================
    // Coarse questions
    // =========================================================================

    public function testIsUnrestrictedAndIsSandboxedAreOppositeCoarseAnswers(): void
    {
        $this->assertTrue(Policy::unrestricted()->isUnrestricted());
        $this->assertFalse(Policy::unrestricted()->isSandboxed());

        $this->assertTrue(Policy::restricted()->isSandboxed());
        $this->assertFalse(Policy::restricted()->isUnrestricted());

        $this->assertFalse(Policy::trusted()->isUnrestricted());
        $this->assertFalse(Policy::trusted()->isSandboxed());
    }

    public function testAnAllowlistOrADenialMakesAPolicyNotUnrestricted(): void
    {
        // `isUnrestricted()` means "the engine's old PHP mode exactly", so a
        // policy that narrows anything — a function list, or a single denial —
        // is not it, even though every rule is on.
        $this->assertFalse(Policy::unrestricted()->allowFunctions('count')->isUnrestricted());
        $this->assertFalse(Policy::unrestricted()->denyFunctions('exec')->isUnrestricted());
    }

    public function testVariableVariablesAloneDoesNotCountAsReachingPhp(): void
    {
        // It resolves against the engine's own scope, so turning it off makes a
        // template no less able to run PHP.
        $this->assertFalse(Policy::restricted()->allowsPhp());
        $this->assertFalse(Policy::default()->denyRule('variableVariables')->allowsPhp());
    }

    public function testStrictTypesIsOnInEveryPresetAndIsNotAReachRule(): void
    {
        // On everywhere, including the sandbox. Not because it constrains what a
        // template can reach, but because the alternative to a type error is a
        // silent coercion — so "unconfigured" and "sandboxed" both mean strict.
        $this->assertTrue(Policy::restricted()->strictTypes());
        $this->assertTrue(Policy::default()->strictTypes());

        // `unrestricted()` is "every rule on", and the digest test flips
        // each one against it, so this has to be true rather than merely
        // defensible.
        $this->assertTrue(Policy::unrestricted()->strictTypes());
        $this->assertTrue(Policy::trusted()->strictTypes());

        // A strict template still reaches no PHP: the declaration changes the
        // contract at a call boundary, not what a template can name. If it
        // counted as reaching PHP, the sandbox would report itself as a sandbox
        // escape — because the sandbox is now strict by construction.
        $this->assertTrue(Policy::restricted()->strictTypes());
        $this->assertFalse(Policy::restricted()->allowsPhp());
        $this->assertTrue(Policy::restricted()->isSandboxed());
        $this->assertFalse(Policy::restricted()->isUnrestricted());
    }

    public function testStrictTypesCanBeDeniedToRecoverWeakMode(): void
    {
        // The escape hatch the default makes necessary: a project that relied on
        // coercion denies one rule and gets the old behaviour back, without
        // opening anything else up.
        $weak = Policy::default()->denyRule('strictTypes');

        $this->assertFalse($weak->strictTypes());
        $this->assertTrue($weak->isSandboxed());
        $this->assertNotSame(Policy::default()->digest(), $weak->digest());
    }

    // =========================================================================
    // The digest drives recompilation
    // =========================================================================

    public function testTheCompiledTemplateRecordsThePolicyDigest(): void
    {
        self::tpl('policy_mark', '{{ name }}');
        $engine = TestClarityEngine::withPolicy(Policy::default()->allowFunctions('count'));
        $engine->renderPartial('policy_mark', ['name' => 'x']);

        $className = self::loadedClassName($engine, 'policy_mark');
        $this->assertSame(
            Policy::default()->allowFunctions('count')->digest(),
            $className::$policyDigest
        );
    }

    public function testChangingAnAllowlistRecompilesACachedTemplate(): void
    {
        // The cache keys on template SOURCE, so without the digest a policy change
        // would be served the class compiled under the old policy.  An allowlist
        // change is the case a `COMPILER_VERSION` bump cannot express.
        //
        // An unregistered filter name resolves to a PHP function of that name, so
        // `allowFunctions()` — which turns the `phpFunctions` rule on as it grants —
        // is what makes a bare `strrev` reachable at all.
        self::tpl('policy_allow', "{{ 'abc' |> strrev }}");

        $restricted = TestClarityEngine::withPolicy(
            Policy::restricted()->allowFunctions('strrev')
        );
        $this->assertSame('cba', $restricted->renderPartial('policy_allow'));

        // Same cache directory, same template, a policy that no longer allows it —
        // the rule stays, and the allowlist names `count` instead of
        // `strrev`. An empty allowlist would be WIDER (no restriction), which is
        // why the narrowing has to be another explicit list.
        $narrower = TestClarityEngine::withPolicy(
            Policy::restricted()->allowFunctions('count')
        );
        try {
            $narrower->renderPartial('policy_allow');
            $this->fail('the cached class must not be reused under a different policy');
        } catch (ClarityException $e) {
            $this->assertStringContainsString('not allowed by this policy', $e->getMessage());
        }

        // And widening it again picks the new policy up too.
        $wider = TestClarityEngine::withPolicy(Policy::unrestricted());
        $this->assertSame('cba', $wider->renderPartial('policy_allow'));
    }

    public function testChangingARuleRecompilesACachedTemplate(): void
    {
        self::tpl('policy_cap', '{{ $obj->name() }}');
        $obj = new class
        {
            public function name(): string
            {
                return 'Alice';
            }
        };

        $without = TestClarityEngine::withPolicy(Policy::restricted());
        try {
            $without->renderPartial('policy_cap', ['obj' => $obj]);
            $this->fail('method calls must be refused under the default policy');
        } catch (ClarityException) {
            $this->addToAssertionCount(1);
        }

        $with = TestClarityEngine::withPolicy(Policy::default()->allowRule('methodCalls'));
        $this->assertSame('Alice', $with->renderPartial('policy_cap', ['obj' => $obj]));
    }

    /**
     * The class the engine compiled and loaded for $view.
     *
     * @return class-string
     */
    private static function loadedClassName(TestClarityEngine $engine, string $view): string
    {
        $prop = new \ReflectionProperty($engine, 'cache');
        //$prop->setAccessible(true);

        /** @var \Clarity\Engine\Cache $cache */
        $cache = $prop->getValue($engine);
        $name  = $cache->getLoadedClassName($view);

        self::assertIsString($name, 'the template must be compiled and loaded');

        return $name;
    }

    // =========================================================================
    // The old predicates are gone
    // =========================================================================

    public function testTheSandboxSetterIsGone(): void
    {
        $this->assertFalse(
            \method_exists(\Clarity\ClarityEngine::class, 'setSandboxMode'),
            'setSandboxMode() is replaced by setPolicy(); it must not survive as a second way to say one thing'
        );
        $this->assertFalse(\method_exists(\Clarity\ClarityEngine::class, 'setDeniedFunctions'));
        $this->assertFalse(\method_exists(\Clarity\ClarityEngine::class, 'getDeniedFunctions'));
    }
}

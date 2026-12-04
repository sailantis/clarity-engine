<?php

namespace Clarity\Engine;

/**
 * Compiler identity shared by the cache and the compiler.
 *
 * This class holds the current compiler version as a single constant.
 * It allows the cache and compiler to check for compatibility without
 * loading the full compiler class and its traits.
 */
final class CompilerVersion
{
    /**
     * Bump when compiler changes alter emitted PHP independently of policy.
     * Policy changes are tracked by the compiled class's policy digest.
     */
    public const CURRENT = 36;

    private function __construct()
    {
    }
}

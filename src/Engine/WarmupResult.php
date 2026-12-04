<?php
namespace Clarity\Engine;

/**
 * Outcome of a warmup run.
 *
 * Warmup compiles templates ahead of the first request, so its result has to
 * answer one question for a deploy script: "may this release go live?" That is
 * {@see ok()}. Everything else is detail for the operator and for CI logs.
 *
 * A template appears in exactly one of the three maps. Failures are kept as the
 * throwable so a caller can print the message, the template line and the stack
 * it chooses, rather than a string this class guessed at.
 */
final class WarmupResult
{
    /**
     * @param array<string,int>           $written   Template name => bytes written.
     * @param array<string,int>           $unchanged Template name => bytes (file already current).
     * @param array<string,\Throwable>    $failed    Template name => the error it raised.
     */
    public function __construct(
        public readonly array $written = [],
        public readonly array $unchanged = [],
        public readonly array $failed = [],
    ) {
    }

    /** Total templates considered, whatever the outcome. */
    public function total(): int
    {
        return \count($this->written) + \count($this->unchanged) + \count($this->failed);
    }

    /** Whether every template compiled. A run with nothing to do is ok. */
    public function ok(): bool
    {
        return $this->failed === [];
    }

    /**
     * One human-readable line, for a deploy log or a CLI summary.
     *
     * Deliberately does not enumerate failures: a caller printing to a terminal
     * wants them one per line, and a summary that inlined them would be unusable
     * past the first few.
     */
    public function summary(): string
    {
        $parts = [];

        if ($this->written !== []) {
            $parts[] = \count($this->written) . ' written';
        }
        if ($this->unchanged !== []) {
            $parts[] = \count($this->unchanged) . ' unchanged';
        }
        if ($this->failed !== []) {
            $parts[] = \count($this->failed) . ' failed';
        }

        return $parts === [] ? 'no templates' : \implode(', ', $parts);
    }
}

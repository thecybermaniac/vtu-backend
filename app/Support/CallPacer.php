<?php

namespace App\Support;

use Closure;

/**
 * Keeps a burst of API calls under a per-minute limit by sleeping just long
 * enough before the call that would exceed it. The clock and the sleeper are
 * injectable so it can be tested without waiting.
 */
final class CallPacer
{
    /** @var array<int,float> timestamps of recent calls */
    private array $calls = [];

    public function __construct(
        private int $maxPerMinute,
        private Closure $now,
        private Closure $sleep,
    ) {}

    public static function real(int $maxPerMinute): self
    {
        return new self(
            $maxPerMinute,
            fn (): float => microtime(true),
            fn (float $seconds) => usleep((int) ($seconds * 1_000_000)),
        );
    }

    /** Call immediately before every request. Returns the seconds it had to wait. */
    public function beforeCall(): float
    {
        $waited = 0.0;
        $this->prune();

        if (count($this->calls) >= $this->maxPerMinute) {
            $waited = max(0.0, $this->calls[0] + 60.0 - ($this->now)() + 0.25);
            ($this->sleep)($waited);
            $this->prune();
        }

        $this->calls[] = ($this->now)();

        return $waited;
    }

    /** A plain pause that goes through the same (injectable) sleeper. */
    public function pause(float $seconds): void
    {
        if ($seconds > 0) {
            ($this->sleep)($seconds);
        }
    }

    private function prune(): void
    {
        $cutoff = ($this->now)() - 60.0;
        $this->calls = array_values(array_filter($this->calls, fn (float $t) => $t > $cutoff));
    }
}

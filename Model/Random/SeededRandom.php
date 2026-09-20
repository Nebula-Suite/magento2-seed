<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Random;

/**
 * Deterministic, platform-independent PRNG.
 *
 * A 32-bit linear congruential generator (Numerical Recipes constants). All arithmetic stays well
 * within PHP's 64-bit signed int range, so there is no float overflow and the sequence is identical
 * on every machine for a given seed. {@see derive()} produces an independent child generator from a
 * phase name, so adding a later phase never shifts the output of earlier ones.
 */
class SeededRandom
{
    private const A = 1664525;
    private const C = 1013904223;
    private const M = 4294967296; // 2^32

    private readonly int $seed;
    private int $state;

    public function __construct(int $seed)
    {
        $this->seed = $seed;
        $this->state = (($seed % self::M) + self::M) % self::M;
    }

    public function next(): int
    {
        $this->state = (self::A * $this->state + self::C) % self::M;

        return $this->state;
    }

    /** @return float in [0, 1) */
    public function float(): float
    {
        return $this->next() / self::M;
    }

    /** Inclusive integer in [$min, $max]. */
    public function range(int $min, int $max): int
    {
        if ($max <= $min) {
            return $min;
        }

        return $min + (int) ($this->float() * ($max - $min + 1));
    }

    /**
     * @template T
     * @param array<int|string, T> $items
     * @return T
     */
    public function pick(array $items)
    {
        $values = array_values($items);

        return $values[$this->range(0, count($values) - 1)];
    }

    /**
     * Derive a stable, independent child generator for a named sub-stream (e.g. a phase).
     * Always derived from the original seed, not the mutated state.
     */
    public function derive(string $name): self
    {
        $hex = substr(hash('sha256', $this->seed . ':' . $name), 0, 15); // 60 bits — safe int

        return new self((int) hexdec($hex));
    }

    public function getSeed(): int
    {
        return $this->seed;
    }
}

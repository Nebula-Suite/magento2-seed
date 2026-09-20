<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Random;

/**
 * Factory for {@see SeededRandom}. Kept hand-written (rather than Magento's generated factory) so the
 * non-injectable int seed is a clean constructor argument.
 */
class SeededRandomFactory
{
    public function create(int $seed): SeededRandom
    {
        return new SeededRandom($seed);
    }
}

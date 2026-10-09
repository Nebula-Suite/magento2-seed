<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Run;

use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;

/**
 * Carries everything a generation phase needs: the deterministic run id, the seed, the loaded
 * profile, the fixed reference date (never wall-clock time), and the root PRNG. Each phase asks for
 * its own independent sub-stream via {@see sub()}. `productCount` is the CLI override of a bulk
 * profile's product count, null when not given.
 */
class RunContext
{
    /** Resolved target store, populated by StoreGenerator; null ⇒ default store. */
    private ?StoreContext $store = null;

    public function __construct(
        public readonly string $runId,
        public readonly int $seed,
        public readonly Profile $profile,
        public readonly string $referenceDate,
        private readonly SeededRandom $random,
        public readonly ?int $productCount = null
    ) {
    }

    /** Independent, stable PRNG stream for a named phase. */
    public function sub(string $name): SeededRandom
    {
        return $this->random->derive($name);
    }

    public function setStore(StoreContext $store): void
    {
        $this->store = $store;
    }

    public function getStore(): ?StoreContext
    {
        return $this->store;
    }
}

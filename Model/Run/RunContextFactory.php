<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Run;

use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandomFactory;

/**
 * Builds a {@see RunContext} for a profile + seed. The run id is deterministic — hash(code:seed) —
 * so re-running the same profile/seed reuses the same id and stays idempotent.
 */
class RunContextFactory
{
    public function __construct(private readonly SeededRandomFactory $randomFactory)
    {
    }

    public function create(Profile $profile, int $seed, ?int $productCount = null): RunContext
    {
        $runId = substr(hash('sha256', $profile->getCode() . ':' . $seed), 0, 16);

        return new RunContext(
            $runId,
            $seed,
            $profile,
            $profile->getReferenceDate(),
            $this->randomFactory->create($seed),
            $productCount
        );
    }
}

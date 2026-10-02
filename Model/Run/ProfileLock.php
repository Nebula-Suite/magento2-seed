<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Run;

use Magento\Framework\Lock\LockManagerInterface;

/**
 * One generate or clean at a time per profile. Two runs on the same profile share their run id and
 * tracking rows, so interleaved runs write config at store views the other one just removed.
 */
class ProfileLock
{
    private const PREFIX = 'siteation_seed_profile_';

    public function __construct(private readonly LockManagerInterface $lockManager)
    {
    }

    /**
     * @template T
     * @param string $profile Profile code.
     * @param callable(): T $work
     * @return T
     * @throws ProfileLockedException when another run holds the profile.
     */
    public function run(string $profile, callable $work): mixed
    {
        $name = self::PREFIX . $profile;
        if (!$this->lockManager->lock($name, 0)) {
            throw new ProfileLockedException(sprintf(
                'Another seed run is active for profile "%s". Wait for it to finish.',
                $profile
            ));
        }

        try {
            return $work();
        } finally {
            $this->lockManager->unlock($name);
        }
    }
}

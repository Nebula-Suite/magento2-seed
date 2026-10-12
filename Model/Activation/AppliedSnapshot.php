<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Activation;

use Magento\Framework\FlagManager;

/**
 * The activation values last written per profile, so an update can tell a shipped default the
 * merchant never touched from a value they set by hand.
 */
class AppliedSnapshot
{
    private const FLAG = 'siteation_seed_activation';

    public function __construct(private readonly FlagManager $flagManager)
    {
    }

    /**
     * @param string $profile
     * @return array<string, string> config path => value, empty when never recorded
     */
    public function get(string $profile): array
    {
        return (array) (($this->all())[$profile] ?? []);
    }

    /**
     * @param string $profile
     * @param array<string, string> $values
     */
    public function save(string $profile, array $values): void
    {
        $all = $this->all();
        $all[$profile] = $values;
        $this->flagManager->saveFlag(self::FLAG, $all);
    }

    /**
     * Adds values to a profile's snapshot, for phases that write config before activation runs.
     *
     * @param string $profile
     * @param array<string, string> $values
     */
    public function merge(string $profile, array $values): void
    {
        $this->save($profile, $values + $this->get($profile));
    }

    /** @return array<string, array<string, string>> */
    private function all(): array
    {
        return (array) ($this->flagManager->getFlagData(self::FLAG) ?? []);
    }
}

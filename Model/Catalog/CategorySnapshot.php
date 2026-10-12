<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Catalog;

use Magento\Framework\FlagManager;

/**
 * The store 0 values a seed run last wrote on each tracked category, so a re-seed can tell a seeded
 * value nobody touched from one a merchant edited.
 */
class CategorySnapshot
{
    private const FLAG = 'siteation_seed_categories';

    public function __construct(private readonly FlagManager $flagManager)
    {
    }

    /**
     * @param string $profile
     * @return array<string, array<string, string>> natural key => attribute code => value
     */
    public function get(string $profile): array
    {
        return (array) ($this->all()[$profile] ?? []);
    }

    /**
     * @param string $profile
     * @param array<string, array<string, string>> $values natural key => attribute code => value
     */
    public function save(string $profile, array $values): void
    {
        $all = $this->all();
        $all[$profile] = $values;
        $this->flagManager->saveFlag(self::FLAG, $all);
    }

    /** @return array<string, array<string, array<string, string>>> */
    private function all(): array
    {
        return (array) ($this->flagManager->getFlagData(self::FLAG) ?? []);
    }
}

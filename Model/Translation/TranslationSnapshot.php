<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Translation;

use Magento\Framework\FlagManager;

/**
 * The store view values a seed run last wrote from the profile i18n files, so a re-seed can tell a seeded
 * value nobody touched from one a merchant edited.
 */
class TranslationSnapshot
{
    private const FLAG = 'siteation_seed_view_translations';

    public function __construct(private readonly FlagManager $flagManager)
    {
    }

    /**
     * @param string $profile
     * @return array<string, array<string, string>> snapshot key => field => value
     */
    public function get(string $profile): array
    {
        return (array) ($this->all()[$profile] ?? []);
    }

    /**
     * @param string $profile
     * @param array<string, array<string, string>> $values snapshot key => field => value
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

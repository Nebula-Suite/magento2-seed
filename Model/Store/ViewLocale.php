<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Store;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Nebula\Seed\Model\Tracking\ContentHash;
use Nebula\Seed\Model\Tracking\EntityTracker;

/**
 * Writes the locale of a store view by the seed's hash rule: a locale the merchant changed in the
 * admin survives a re-run, an unchanged one is not rewritten.
 */
class ViewLocale
{
    private const PATH = 'general/locale/code';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker,
        private readonly WriterInterface $configWriter
    ) {
    }

    /**
     * @param string $runId
     * @param string $profile
     * @param int $viewId
     * @param string $locale locale the profile ships for the view
     * @param bool $claim replace a locale the seed did not write, for a profile's first run on an existing view
     * @return bool true when the config value was written
     */
    public function apply(string $runId, string $profile, int $viewId, string $locale, bool $claim = false): bool
    {
        $key = ScopeInterface::SCOPE_STORES . '/' . $viewId . '/' . self::PATH;
        $current = $this->current($viewId);
        $shipped = ContentHash::of(['value' => $locale]);
        $stored = $this->tracker->contentHash($profile, EntityTracker::TYPE_CONFIG, $key);
        $decision = $current === null
            ? ContentHash::UPDATE
            : ContentHash::decide($stored, ContentHash::of(['value' => $current]), $shipped);

        if ($decision === ContentHash::MERCHANT) {
            if (!$claim) {
                return false;
            }
            $decision = ContentHash::UPDATE;
        }

        $write = $decision === ContentHash::UPDATE;
        if ($write) {
            $this->configWriter->save(self::PATH, $locale, ScopeInterface::SCOPE_STORES, $viewId);
        }
        if ($decision !== ContentHash::CURRENT) {
            $this->tracker->record($runId, $profile, EntityTracker::TYPE_CONFIG, $key, $key);
            $this->tracker->saveContentHash($profile, EntityTracker::TYPE_CONFIG, $key, $shipped);
        }

        return $write;
    }

    /**
     * @param int $viewId
     * @return string|null null when the view has no locale row of its own
     */
    private function current(int $viewId): ?string
    {
        $connection = $this->resource->getConnection();
        $value = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('core_config_data'), ['value'])
                ->where('scope = ?', ScopeInterface::SCOPE_STORES)
                ->where('scope_id = ?', $viewId)
                ->where('path = ?', self::PATH)
        );

        return $value === false || $value === null ? null : (string) $value;
    }
}

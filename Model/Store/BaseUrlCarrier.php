<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Store;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Siteation\Seed\Model\Tracking\EntityTracker;

/**
 * Keeps a store view's own base URLs across `seed:generate --fresh`. The clean deletes the view and its
 * store-scope config, and the regenerated view gets a new store_id. Profiles without a `host` never write
 * a base URL, so the one set by hand per install would be lost and the subdomain would fall back to the
 * main shop. Views are matched by code; a base URL the new run wrote itself wins.
 */
class BaseUrlCarrier
{
    private const PATHS = ['web/unsecure/base_url', 'web/secure/base_url'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly WriterInterface $configWriter,
        private readonly EntityTracker $tracker
    ) {
    }

    /**
     * Reads the store-scope base URLs of the profile's tracked store views.
     *
     * @param string $profileCode
     * @return array<string, array<string, string>> view code => config path => value
     */
    public function capture(string $profileCode): array
    {
        $codes = [];
        foreach ($this->tracker->entries($profileCode, null) as $entry) {
            if ($entry['entity_type'] === EntityTracker::TYPE_STORE_VIEW) {
                $codes[] = $entry['natural_key'];
            }
        }
        if ($codes === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['s' => $this->resource->getTableName('store')], ['code'])
            ->join(
                ['c' => $this->resource->getTableName('core_config_data')],
                'c.scope = ' . $connection->quote(ScopeInterface::SCOPE_STORES) . ' AND c.scope_id = s.store_id',
                ['path', 'value']
            )
            ->where('s.code IN (?)', $codes)
            ->where('c.path IN (?)', self::PATHS);

        $snapshot = [];
        foreach ($connection->fetchAll($select) as $row) {
            $snapshot[(string) $row['code']][(string) $row['path']] = (string) $row['value'];
        }

        return $snapshot;
    }

    /**
     * Writes captured base URLs onto the recreated views that have none of their own.
     *
     * @param array<string, array<string, string>> $snapshot as returned by capture()
     * @return int number of config rows written
     */
    public function restore(array $snapshot): int
    {
        if ($snapshot === []) {
            return 0;
        }

        $connection = $this->resource->getConnection();
        $storeTable = $this->resource->getTableName('store');
        $configTable = $this->resource->getTableName('core_config_data');
        $written = 0;
        foreach ($snapshot as $code => $values) {
            $storeId = (int) $connection->fetchOne(
                $connection->select()->from($storeTable, ['store_id'])->where('code = ?', $code)
            );
            if ($storeId <= 1) {
                continue;
            }
            foreach ($values as $path => $value) {
                $exists = $connection->fetchOne(
                    $connection->select()->from($configTable, ['config_id'])
                        ->where('scope = ?', ScopeInterface::SCOPE_STORES)
                        ->where('scope_id = ?', $storeId)
                        ->where('path = ?', $path)
                );
                if ($exists === false || $exists === null) {
                    $this->configWriter->save($path, $value, ScopeInterface::SCOPE_STORES, $storeId);
                    $written++;
                }
            }
        }

        return $written;
    }
}

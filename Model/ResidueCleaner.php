<?php

declare(strict_types=1);

namespace Siteation\Seed\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;

/**
 * Removes what entity deletion leaves behind: stock rows of deleted products, store view feed and
 * grid rows, and the empty resize cache directories. Every delete is keyed to an id or SKU the
 * run tracked, so nothing belonging to anyone else is touched.
 */
class ResidueCleaner
{
    private const CACHE_DIR = 'catalog/product/cache';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Filesystem $filesystem
    ) {
    }

    /**
     * @param string[] $skus
     * @param int[] $productIds
     */
    public function removeProductStock(array $skus, array $productIds): void
    {
        $connection = $this->resource->getConnection();
        $entity = $this->resource->getTableName('catalog_product_entity');

        if ($productIds !== []) {
            $existing = $connection->fetchCol(
                $connection->select()->from($entity, 'entity_id')->where('entity_id IN (?)', $productIds)
            );
            $gone = array_diff($productIds, array_map('intval', $existing));
            if ($gone !== []) {
                $connection->delete(
                    $this->resource->getTableName('cataloginventory_stock_status'),
                    ['product_id IN (?)' => array_values($gone)]
                );
            }
        }

        if ($skus !== []) {
            $existing = $connection->fetchCol(
                $connection->select()->from($entity, 'sku')->where('sku IN (?)', $skus)
            );
            $present = array_map('strtolower', $existing);
            $gone = array_filter($skus, static fn (string $sku): bool => !in_array(strtolower($sku), $present, true));
            if ($gone !== []) {
                $connection->delete(
                    $this->resource->getTableName('inventory_source_item'),
                    ['sku IN (?)' => array_values($gone)]
                );
            }
        }
    }

    public function removeStoreView(int $storeId): void
    {
        $connection = $this->resource->getConnection();
        $connection->delete($this->resource->getTableName('stores_data_exporter'), ['id = ?' => $storeId]);
        $connection->delete($this->resource->getTableName('design_config_grid_flat'), ['store_id = ?' => $storeId]);
    }

    /** Prunes every empty directory under the cache root, whoever created it, and leaves the root itself in place. */
    public function removeEmptyImageCacheDirs(): void
    {
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        if (!$media->isDirectory(self::CACHE_DIR)) {
            return;
        }

        $this->pruneEmpty($media->getAbsolutePath(self::CACHE_DIR), false);
    }

    private function pruneEmpty(string $directory, bool $removeSelf): bool
    {
        $empty = true;
        foreach (scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $directory . '/' . $name;
            if (is_dir($path) && !is_link($path) && $this->pruneEmpty($path, true)) {
                continue;
            }
            $empty = false;
        }

        if ($empty && $removeSelf) {
            return @rmdir($directory);
        }

        return false;
    }
}

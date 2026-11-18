<?php

declare(strict_types=1);

namespace Siteation\Seed\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;

/**
 * Removes what entity deletion leaves behind: stock rows of deleted products, sales grid, tax,
 * shipment source, reservation and quote rows of deleted orders, bestseller and review aggregates of
 * deleted products, store view feed and grid rows, and the empty resize cache directories. Every
 * delete is keyed to an id or SKU the run tracked, so nothing belonging to anyone else is touched.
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

    /**
     * Reads what still links a tracked order to rows that do not cascade with it. Must run before
     * the orders are deleted.
     *
     * @param int[] $orderIds
     * @return array{quotes: int[], shipments: int[], reservations: array<int, array{order_id: int, increment_id: string, skus: string[], stock_ids: int[]}>}
     */
    public function salesReferences(array $orderIds): array
    {
        $references = ['quotes' => [], 'shipments' => [], 'reservations' => []];
        if ($orderIds === []) {
            return $references;
        }

        $connection = $this->resource->getConnection();
        foreach (array_chunk($orderIds, 1000) as $batch) {
            $orders = $connection->fetchAll(
                $connection->select()
                    ->from(['o' => $this->resource->getTableName('sales_order')], ['entity_id', 'quote_id', 'increment_id'])
                    ->joinLeft(['s' => $this->resource->getTableName('store')], 's.store_id = o.store_id', [])
                    ->joinLeft(['w' => $this->resource->getTableName('store_website')], 'w.website_id = s.website_id', [])
                    ->joinLeft(
                        ['c' => $this->resource->getTableName('inventory_stock_sales_channel')],
                        'c.type = \'website\' AND c.code = w.code',
                        ['stock_id']
                    )
                    ->where('o.entity_id IN (?)', $batch)
            );
            $skus = [];
            $items = $connection->fetchAll(
                $connection->select()
                    ->from($this->resource->getTableName('sales_order_item'), ['order_id', 'sku'])
                    ->where('order_id IN (?)', $batch)
            );
            foreach ($items as $item) {
                $skus[(int) $item['order_id']][] = (string) $item['sku'];
            }
            $byOrder = [];
            foreach ($orders as $order) {
                if ((int) ($order['quote_id'] ?? 0) > 0) {
                    $references['quotes'][] = (int) $order['quote_id'];
                }
                $orderId = (int) $order['entity_id'];
                $byOrder[$orderId] ??= [
                    'order_id' => $orderId,
                    'increment_id' => (string) ($order['increment_id'] ?? ''),
                    'skus' => array_values(array_unique($skus[$orderId] ?? [])),
                    'stock_ids' => [],
                ];
                if ((int) ($order['stock_id'] ?? 0) > 0) {
                    $byOrder[$orderId]['stock_ids'][] = (int) $order['stock_id'];
                }
            }
            array_push($references['reservations'], ...array_values($byOrder));
            $shipments = $connection->fetchCol(
                $connection->select()
                    ->from($this->resource->getTableName('sales_shipment'), 'entity_id')
                    ->where('order_id IN (?)', $batch)
            );
            array_push($references['shipments'], ...array_map('intval', $shipments));
        }

        return $references;
    }

    /**
     * Deletes the grid, tax, shipment source, reservation and quote rows of orders that are gone.
     * Order ids are never reused, so the grid and tax rows are matched on them directly; the rest
     * is matched on what salesReferences() read before the delete.
     *
     * @param int[] $orderIds
     * @param array{quotes: int[], shipments: int[], reservations: array<int, array{order_id: int, increment_id: string, skus: string[], stock_ids: int[]}>} $references
     */
    public function removeSalesResidue(array $orderIds, array $references): void
    {
        $connection = $this->resource->getConnection();
        foreach (array_chunk($orderIds, 1000) as $batch) {
            foreach (['sales_invoice_grid', 'sales_shipment_grid', 'sales_creditmemo_grid', 'sales_order_tax'] as $table) {
                $connection->delete($this->resource->getTableName($table), ['order_id IN (?)' => $batch]);
            }
        }
        foreach (array_chunk(array_values(array_unique($references['shipments'])), 1000) as $batch) {
            $connection->delete($this->resource->getTableName('inventory_shipment_source'), ['shipment_id IN (?)' => $batch]);
        }
        foreach ($references['reservations'] as $reservation) {
            $this->removeReservations($reservation);
        }
        foreach (array_chunk(array_values(array_unique($references['quotes'])), 1000) as $batch) {
            $connection->delete($this->resource->getTableName('quote'), ['entity_id IN (?)' => $batch]);
        }
    }

    /**
     * Deletes the reservations of one deleted order. Placed reservations carry no order id yet and
     * increment ids repeat across store views, so those are matched on increment id plus the order's
     * own skus and stock; later ones carry the order id.
     *
     * @param array{order_id: int, increment_id: string, skus: string[], stock_ids: int[]} $reservation
     */
    private function removeReservations(array $reservation): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('inventory_reservation');
        $objectType = 'JSON_UNQUOTE(JSON_EXTRACT(metadata, \'$.object_type\')) = ?';
        $objectId = 'JSON_UNQUOTE(JSON_EXTRACT(metadata, \'$.object_id\'))';

        $connection->delete($table, [$objectType => 'order', $objectId . ' = ?' => (string) $reservation['order_id']]);
        if ($reservation['increment_id'] === '' || $reservation['skus'] === [] || $reservation['stock_ids'] === []) {
            return;
        }
        $connection->delete($table, [
            $objectType => 'order',
            $objectId . ' = ?' => '',
            'JSON_UNQUOTE(JSON_EXTRACT(metadata, \'$.object_increment_id\')) = ?' => $reservation['increment_id'],
            'sku IN (?)' => $reservation['skus'],
            'stock_id IN (?)' => $reservation['stock_ids'],
        ]);
    }

    /**
     * Bestseller and review summary rows carry no foreign key to the product, so those of deleted
     * products stay behind.
     *
     * @param int[] $productIds
     */
    public function removeProductAggregates(array $productIds): void
    {
        if ($productIds === []) {
            return;
        }

        $connection = $this->resource->getConnection();
        $existing = $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName('catalog_product_entity'), 'entity_id')
                ->where('entity_id IN (?)', $productIds)
        );
        $gone = array_values(array_diff($productIds, array_map('intval', $existing)));
        if ($gone === []) {
            return;
        }

        foreach (['daily', 'monthly', 'yearly'] as $period) {
            $connection->delete(
                $this->resource->getTableName('sales_bestsellers_aggregated_' . $period),
                ['product_id IN (?)' => $gone]
            );
        }
        $productEntityType = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('review_entity'), 'entity_id')
                ->where('entity_code = ?', 'product')
        );
        if ($productEntityType !== false && $productEntityType !== null) {
            $connection->delete(
                $this->resource->getTableName('review_entity_summary'),
                ['entity_type = ?' => (int) $productEntityType, 'entity_pk_value IN (?)' => $gone]
            );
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

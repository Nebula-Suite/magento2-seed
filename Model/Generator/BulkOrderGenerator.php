<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Optional high-volume order tier: inserts orders directly (event-less) for report/dashboard volume,
 * far faster than the correct quote->submit tier. OFF by default — runs only when orders.json has a
 * `bulk` section. These orders have NO invoices/shipments/credit-memos (so invoiced/refunded reports
 * are unaffected), but populate the order grid, order count, and revenue-by-date. Teardown is a batched
 * cascade delete. Rows are entity-id-assigned so all tables insert in bulk.
 */
class BulkOrderGenerator implements GeneratorInterface
{
    private const ORDER_CHUNK = 200;
    private const ROW_CHUNK = 500;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'bulk-orders';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $bulk = (array) (($context->profile->get('orders', [])['bulk']) ?? []);
        $count = (int) ($bulk['count'] ?? 0);
        if ($count < 1) {
            $output->writeln('  <comment>No bulk order config; skipping bulk orders.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();
        if ($this->profileHasBulk($profileCode)) {
            $output->writeln('  <comment>Bulk orders already exist for this profile; use --fresh to regenerate.</comment>');
            return;
        }

        $products = $this->orderableProducts($profileCode);
        $customers = $this->trackedCustomers($profileCode);
        if ($products === [] || $customers === []) {
            $output->writeln('  <comment>No orderable products or customers; skipping bulk orders.</comment>');
            return;
        }

        $storeCtx = $context->getStore();
        $storeId = $storeCtx !== null ? $storeCtx->storeViewId : (int) $this->storeManager->getStore()->getId();
        $store = $this->storeManager->getStore($storeId);
        $storeName = (string) $store->getName();
        $currency = (string) $store->getBaseCurrencyCode();

        $itemsRange = $bulk['items_per_order'] ?? [1, 3];
        $statusMix = (array) ($bulk['status_mix'] ?? ['complete' => 5, 'processing' => 3, 'pending' => 1, 'closed' => 1]);
        $spreadDays = (int) (($context->profile->get('orders', [])['date_spread_days']) ?? 365);
        $referenceTs = strtotime($context->referenceDate) ?: strtotime('2026-01-01');

        $connection = $this->resource->getConnection();
        $maxId = (int) ($connection->fetchOne('SELECT MAX(entity_id) FROM ' . $this->t('sales_order')) ?: 0);

        $random = $context->sub('bulk');
        $orders = [];
        $items = [];
        $addresses = [];
        $payments = [];
        $grid = [];
        $tracking = [];

        for ($i = 0; $i < $count; $i++) {
            $orderId = $maxId + 1 + $i;
            $incrementId = 'SDB-' . $orderId;
            $customer = $customers[$random->range(0, count($customers) - 1)];
            $status = $this->weightedPick($statusMix, $random);
            $state = $status === 'pending' ? 'new' : $status;
            $createdAt = date(
                'Y-m-d H:i:s',
                $referenceTs - ($random->range(0, max(1, $spreadDays)) * 86400) - $random->range(0, 86399)
            );
            $customerName = trim($customer['firstname'] . ' ' . $customer['lastname']);

            $lineCount = $random->range((int) ($itemsRange[0] ?? 1), (int) ($itemsRange[1] ?? 3));
            $subtotal = 0.0;
            $qtyTotal = 0.0;
            for ($l = 0; $l < $lineCount; $l++) {
                $p = $products[$random->range(0, count($products) - 1)];
                $qty = $random->range(1, 3);
                $rowTotal = round((float) $p['price'] * $qty, 2);
                $subtotal += $rowTotal;
                $qtyTotal += $qty;
                $items[] = [
                    'order_id' => $orderId,
                    'store_id' => $storeId,
                    'product_id' => (int) $p['id'],
                    'product_type' => 'simple',
                    'sku' => $p['sku'],
                    'name' => $p['name'],
                    'qty_ordered' => $qty,
                    'price' => (float) $p['price'],
                    'base_price' => (float) $p['price'],
                    'original_price' => (float) $p['price'],
                    'row_total' => $rowTotal,
                    'base_row_total' => $rowTotal,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ];
            }
            $grand = round($subtotal, 2);
            $paid = in_array($status, ['complete', 'processing', 'closed'], true) ? $grand : null;

            $orders[] = [
                'entity_id' => $orderId,
                'increment_id' => $incrementId,
                'store_id' => $storeId,
                'store_name' => $storeName,
                'state' => $state,
                'status' => $status,
                'customer_id' => (int) $customer['entity_id'],
                'customer_email' => $customer['email'],
                'customer_firstname' => $customer['firstname'],
                'customer_lastname' => $customer['lastname'],
                'customer_is_guest' => 0,
                'customer_group_id' => (int) $customer['group_id'],
                'base_currency_code' => $currency,
                'global_currency_code' => $currency,
                'order_currency_code' => $currency,
                'store_currency_code' => $currency,
                'base_to_global_rate' => 1,
                'base_to_order_rate' => 1,
                'store_to_base_rate' => 1,
                'store_to_order_rate' => 1,
                'subtotal' => $grand,
                'base_subtotal' => $grand,
                'grand_total' => $grand,
                'base_grand_total' => $grand,
                'total_paid' => $paid,
                'base_total_paid' => $paid,
                'total_qty_ordered' => $qtyTotal,
                'total_item_count' => $lineCount,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];

            foreach (['billing', 'shipping'] as $addrType) {
                $addresses[] = [
                    'parent_id' => $orderId,
                    'address_type' => $addrType,
                    'firstname' => $customer['firstname'],
                    'lastname' => $customer['lastname'],
                    'street' => $customer['street'] ?? 'Sample Street 1',
                    'city' => $customer['city'] ?? 'Amsterdam',
                    'postcode' => $customer['postcode'] ?? '1011 AA',
                    'country_id' => $customer['country_id'] ?? 'NL',
                    'region' => $customer['region'],
                    'region_id' => $customer['region_id'],
                    'telephone' => $customer['telephone'] ?? '0600000000',
                    'email' => $customer['email'],
                ];
            }

            $payments[] = [
                'parent_id' => $orderId,
                'method' => 'checkmo',
                'base_amount_ordered' => $grand,
                'amount_ordered' => $grand,
            ];

            $grid[] = [
                'entity_id' => $orderId,
                'increment_id' => $incrementId,
                'store_id' => $storeId,
                'store_name' => $storeName,
                'status' => $status,
                'order_currency_code' => $currency,
                'base_grand_total' => $grand,
                'grand_total' => $grand,
                'base_total_paid' => $paid,
                'total_paid' => $paid,
                'customer_name' => $customerName,
                'customer_email' => $customer['email'],
                'billing_name' => $customerName,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];

            $tracking[] = [
                'run_id' => $context->runId,
                'profile' => $profileCode,
                'entity_type' => EntityTracker::TYPE_BULK_ORDER,
                'entity_id' => (string) $orderId,
                'natural_key' => $incrementId,
            ];
        }

        // Atomic: a partial failure (e.g. a bad column) must not leave orphaned, untracked orders.
        $connection->beginTransaction();
        try {
            $this->insertChunks($this->t('sales_order'), $orders, self::ORDER_CHUNK);
            $this->insertChunks($this->t('sales_order_item'), $items, self::ROW_CHUNK);
            $this->insertChunks($this->t('sales_order_address'), $addresses, self::ROW_CHUNK);
            $this->insertChunks($this->t('sales_order_payment'), $payments, self::ORDER_CHUNK);
            $this->insertChunks($this->t('sales_order_grid'), $grid, self::ORDER_CHUNK);
            $this->insertChunks($this->t(EntityTracker::TABLE), $tracking, self::ROW_CHUNK);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $output->writeln(sprintf('  <info>%d bulk orders inserted (event-less; no invoices/shipments).</info>', $count));
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function insertChunks(string $table, array $rows, int $chunk): void
    {
        if ($rows === []) {
            return;
        }
        $connection = $this->resource->getConnection();
        foreach (array_chunk($rows, $chunk) as $batch) {
            $connection->insertMultiple($table, $batch);
        }
    }

    private function profileHasBulk(string $profileCode): bool
    {
        foreach ($this->tracker->entries($profileCode, null) as $entry) {
            if ($entry['entity_type'] === EntityTracker::TYPE_BULK_ORDER) {
                return true;
            }
        }

        return false;
    }

    /**
     * The profile's tracked simple products, so a declared catalog with its own SKUs counts too.
     *
     * @return array<int, array{id:int, sku:string, name:string, price:float}>
     */
    private function orderableProducts(string $profileCode): array
    {
        $tracked = array_filter(array_map(
            'intval',
            array_column($this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_PRODUCT), 'entity_id')
        ));
        if ($tracked === []) {
            return [];
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect(['name', 'price'])
            ->addFieldToFilter('entity_id', ['in' => array_values($tracked)])
            ->addFieldToFilter('type_id', 'simple')
            ->setOrder('entity_id', 'ASC');

        $out = [];
        foreach ($collection as $product) {
            $out[] = [
                'id' => (int) $product->getId(),
                'sku' => (string) $product->getSku(),
                'name' => (string) $product->getName(),
                'price' => (float) $product->getPrice(),
            ];
        }

        return $out;
    }

    /**
     * Tracked customers with their default billing address, which the order addresses copy.
     *
     * @return array<int, array<string, ?string>>
     */
    private function trackedCustomers(string $profileCode): array
    {
        $ids = [];
        foreach ($this->tracker->entries($profileCode, null) as $entry) {
            if ($entry['entity_type'] === EntityTracker::TYPE_CUSTOMER) {
                $ids[] = (int) $entry['entity_id'];
            }
        }
        if ($ids === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['c' => $this->t('customer_entity')], ['entity_id', 'email', 'firstname', 'lastname', 'group_id'])
            ->joinLeft(
                ['a' => $this->t('customer_address_entity')],
                'a.entity_id = c.default_billing',
                ['street', 'city', 'postcode', 'country_id', 'region', 'region_id', 'telephone']
            )
            ->where('c.entity_id IN (?)', $ids)
            ->order('c.entity_id ASC');

        return $connection->fetchAll($select);
    }

    /** @param array<string, int|float> $weights */
    private function weightedPick(array $weights, SeededRandom $random): string
    {
        $total = (int) array_sum($weights);
        if ($total <= 0) {
            return 'complete';
        }
        $roll = $random->range(1, $total);
        $cursor = 0;
        foreach ($weights as $key => $weight) {
            $cursor += (int) $weight;
            if ($roll <= $cursor) {
                return (string) $key;
            }
        }

        return (string) array_key_first($weights);
    }

    private function t(string $table): string
    {
        return $this->resource->getTableName($table);
    }
}

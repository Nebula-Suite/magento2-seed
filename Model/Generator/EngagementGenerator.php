<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Generator;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Compare\ItemFactory as CompareItemFactory;
use Magento\Catalog\Model\ResourceModel\Product\Compare\Item as CompareItemResource;
use Magento\Framework\App\ResourceConnection;
use Magento\ProductAlert\Model\PriceFactory as PriceAlertFactory;
use Magento\ProductAlert\Model\ResourceModel\Price as PriceAlertResource;
use Magento\Wishlist\Model\WishlistFactory;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Customer engagement data from extras.engagement: wishlists, compare lists and price alerts for a
 * deterministic share of the profile's customers. All three cascade with their customer or product
 * (FK), so nothing here needs tracking.
 */
class EngagementGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly WishlistFactory $wishlistFactory,
        private readonly CompareItemFactory $compareItemFactory,
        private readonly CompareItemResource $compareItemResource,
        private readonly PriceAlertFactory $priceAlertFactory,
        private readonly PriceAlertResource $priceAlertResource,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'engagement';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['engagement'] ?? []);
        if ($config === []) {
            $output->writeln('  <comment>No engagement config; skipping.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();
        $customers = array_map(
            static fn (array $entry): int => (int) $entry['entity_id'],
            $this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_CUSTOMER)
        );
        $products = array_map(
            static fn (array $entry): int => (int) $entry['entity_id'],
            $this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_PRODUCT)
        );

        if ($customers === [] || $products === []) {
            $output->writeln('  <comment>No customers or products to engage.</comment>');
            return;
        }

        $store = $context->getStore();
        $storeId = $store?->storeViewId ?? 1;
        $websiteId = $store?->websiteId ?? 1;

        $wishlistItems = $this->fillWishlists($context, $config, $customers, $products);
        $compareItems = $this->fillCompareLists($config, $customers, $products, $storeId);
        $alerts = $this->fillPriceAlerts($config, $customers, $products, $websiteId, $storeId);

        $output->writeln(sprintf(
            '  <info>%d wishlist item(s), %d compare item(s), %d price alert(s).</info>',
            $wishlistItems,
            $compareItems,
            $alerts
        ));
    }

    /**
     * @param array<string, mixed> $config
     * @param int[] $customers
     * @param int[] $products
     */
    private function fillWishlists(RunContext $context, array $config, array $customers, array $products): int
    {
        $share = (float) ($config['wishlist_share'] ?? 0.5);
        $perCustomer = (int) ($config['wishlist_items'] ?? 2);
        if ($share <= 0 || $perCustomer < 1) {
            return 0;
        }

        $every = max(1, (int) round(1 / $share));
        $created = 0;
        foreach ($customers as $i => $customerId) {
            if ($i % $every !== 0) {
                continue;
            }
            $random = $context->sub('wishlist:' . $customerId);
            $wishlist = $this->wishlistFactory->create()->loadByCustomerId($customerId, true);
            $existing = $this->wishlistProductIds((int) $wishlist->getId());
            if ($existing !== []) {
                continue;
            }
            for ($n = 0; $n < $perCustomer; $n++) {
                $productId = $products[$random->range(0, count($products) - 1)];
                if (in_array($productId, $existing, true)) {
                    continue;
                }
                $existing[] = $productId;
                try {
                    $item = $wishlist->addNewItem($this->productRepository->getById($productId));
                    if (is_object($item)) {
                        $created++;
                    }
                } catch (\Throwable) {
                    // Product not salable on this store; skip.
                }
            }
            $wishlist->save();
        }

        return $created;
    }

    /**
     * Products already on a wishlist, read from the table. The wishlist model's item collection
     * filters by store, visibility and stock, so it misses rows and a rerun would add them again.
     *
     * @return int[]
     */
    private function wishlistProductIds(int $wishlistId): array
    {
        if ($wishlistId < 1) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName('wishlist_item'), 'product_id')
                ->where('wishlist_id = ?', $wishlistId)
        );

        return array_map('intval', $rows);
    }

    /**
     * @param array<string, mixed> $config
     * @param int[] $customers
     * @param int[] $products
     */
    private function fillCompareLists(array $config, array $customers, array $products, int $storeId): int
    {
        $customerCount = min((int) ($config['compare_customers'] ?? 3), count($customers));
        $perCustomer = (int) ($config['compare_items'] ?? 3);
        if ($customerCount < 1 || $perCustomer < 1) {
            return 0;
        }

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_compare_item');
        $created = 0;

        for ($i = 0; $i < $customerCount; $i++) {
            $customerId = $customers[$i];
            for ($n = 0; $n < $perCustomer; $n++) {
                $productId = $products[($i * $perCustomer + $n) % count($products)];
                $exists = (bool) $connection->fetchOne(
                    $connection->select()->from($table, 'catalog_compare_item_id')
                        ->where('customer_id = ?', $customerId)->where('product_id = ?', $productId)
                );
                if ($exists) {
                    continue;
                }
                $item = $this->compareItemFactory->create();
                $item->setCustomerId($customerId)->setProductId($productId)->setStoreId($storeId);
                $this->compareItemResource->save($item);
                $created++;
            }
        }

        return $created;
    }

    /**
     * @param array<string, mixed> $config
     * @param int[] $customers
     * @param int[] $products
     */
    private function fillPriceAlerts(array $config, array $customers, array $products, int $websiteId, int $storeId): int
    {
        $count = (int) ($config['price_alerts'] ?? 0);
        if ($count < 1) {
            return 0;
        }

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('product_alert_price');
        $created = 0;

        for ($i = 0; $i < $count; $i++) {
            $customerId = $customers[$i % count($customers)];
            $productId = $products[($i * 3) % count($products)];
            $exists = (bool) $connection->fetchOne(
                $connection->select()->from($table, 'alert_price_id')
                    ->where('customer_id = ?', $customerId)->where('product_id = ?', $productId)
                    ->where('website_id = ?', $websiteId)
            );
            if ($exists) {
                continue;
            }
            try {
                $price = (float) $this->productRepository->getById($productId)->getPrice();
            } catch (\Throwable) {
                continue;
            }
            $alert = $this->priceAlertFactory->create();
            $alert->setCustomerId($customerId)
                ->setProductId($productId)
                ->setPrice(round($price * 0.9, 2))
                ->setWebsiteId($websiteId)
                ->setStoreId($storeId);
            $this->priceAlertResource->save($alert);
            $created++;
        }

        return $created;
    }
}

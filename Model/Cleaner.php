<?php

declare(strict_types=1);

namespace Siteation\Seed\Model;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Eav\Api\AttributeGroupRepositoryInterface;
use Magento\Eav\Api\AttributeSetRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\GroupFactory;
use Magento\Store\Model\ResourceModel\Group as GroupResource;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Model\ResourceModel\Website as WebsiteResource;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\WebsiteFactory;
use Magento\Tax\Api\TaxClassRepositoryInterface;
use Magento\Tax\Api\TaxRateRepositoryInterface;
use Magento\Tax\Api\TaxRuleRepositoryInterface;
use Siteation\Seed\Model\Catalog\AttributeUsage;
use Siteation\Seed\Model\Media\ContentAssetLookupGuard;
use Siteation\Seed\Model\Media\ProductImageRemover;
use Siteation\Seed\Model\Store\ValetEnvWriter;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Siteation\Seed\Model\Translation\StoreValues;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Removes exactly the entities recorded for a profile or run, newest-first (children before parents),
 * then clears the tracking rows. Shared by the clean command and `generate --fresh`.
 */
class Cleaner
{
    public function __construct(
        private readonly EntityTracker $tracker,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly ProductAttributeRepositoryInterface $attributeRepository,
        private readonly AttributeSetRepositoryInterface $attributeSetRepository,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly PageRepositoryInterface $pageRepository,
        private readonly BlockRepositoryInterface $blockRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly StoreFactory $storeFactory,
        private readonly StoreResource $storeResource,
        private readonly GroupFactory $groupFactory,
        private readonly GroupResource $groupResource,
        private readonly WebsiteFactory $websiteFactory,
        private readonly WebsiteResource $websiteResource,
        private readonly ResourceConnection $resource,
        private readonly ValetEnvWriter $hostMap,
        private readonly Registry $registry,
        private readonly TaxRateRepositoryInterface $taxRateRepository,
        private readonly TaxRuleRepositoryInterface $taxRuleRepository,
        private readonly TaxClassRepositoryInterface $taxClassRepository,
        private readonly ExtrasRemover $extrasRemover,
        private readonly ProductImageRemover $productImageRemover,
        private readonly ResidueCleaner $residueCleaner,
        private readonly ContentAssetLookupGuard $assetLookupGuard,
        private readonly ProductAttributeOptionManagementInterface $optionManagement,
        private readonly AttributeGroupRepositoryInterface $attributeGroupRepository,
        private readonly AttributeUsage $attributeUsage,
        private readonly StoreValues $storeValues
    ) {
    }

    public function clean(?string $profile, ?string $runId, OutputInterface $output): int
    {
        $this->enableSecureArea();

        $removed = 0;
        $touchedStores = false;
        $bulkOrderIds = [];
        $orderIds = [];
        $salesReferences = ['quotes' => [], 'shipments' => [], 'reservations' => []];
        $productImages = [];
        $productSkus = [];
        $productIds = [];
        $attributeSets = [];
        $attributeEntries = [];
        $keptSetIds = [];
        foreach ($this->tracker->entries($profile, $runId) as $entry) {
            if ($entry['entity_type'] === EntityTracker::TYPE_MEDIA_FILE) {
                // Only removable once no product links them, so after the product deletes.
                $productImages[] = $entry['natural_key'];
                continue;
            }
            if ($entry['entity_type'] === EntityTracker::TYPE_BULK_ORDER) {
                // Batched cascade delete below — far faster than per-order repository deletes.
                $bulkOrderIds[] = (int) $entry['entity_id'];
                continue;
            }
            if ($entry['entity_type'] === EntityTracker::TYPE_ATTRIBUTE_SET) {
                // Deleting a set takes its products with it, so only once every product is gone.
                $attributeSets[] = $entry;
                continue;
            }
            if ($entry['entity_type'] === EntityTracker::TYPE_ORDER) {
                $orderIds[] = (int) $entry['entity_id'];
                $salesReferences = $this->mergeReferences(
                    $salesReferences,
                    $this->residueCleaner->salesReferences([(int) $entry['entity_id']])
                );
            }
            if ($this->attributeCode($entry) !== null) {
                // Whether others use an attribute as a configurable axis is only known once
                // every product of the profile is gone, whatever order the rows were recorded in.
                $attributeEntries[] = $entry;
                continue;
            }
            if ($entry['entity_type'] === EntityTracker::TYPE_PRODUCT) {
                $productSkus[] = $entry['natural_key'];
                if ($entry['entity_id'] !== '') {
                    $productIds[] = (int) $entry['entity_id'];
                }
            }
            if (in_array($entry['entity_type'], [EntityTracker::TYPE_STORE_VIEW, EntityTracker::TYPE_STORE_GROUP, EntityTracker::TYPE_WEBSITE], true)) {
                $touchedStores = true;
            }
            if ($entry['entity_type'] === EntityTracker::TYPE_CONFIG
                && $this->tracker->isTrackedElsewhere($profile, $runId, EntityTracker::TYPE_CONFIG, $entry['natural_key'])
            ) {
                $output->writeln(sprintf(
                    '  <comment>Kept config "%s": another profile still tracks it.</comment>',
                    $entry['natural_key']
                ));
                continue;
            }
            if ($this->remove($entry['entity_type'], $entry['entity_id'], $entry['natural_key'])) {
                $removed++;
            }
        }

        $keptAxisCodes = null;
        foreach ($attributeEntries as $entry) {
            $keptAxisCodes ??= $this->attributeUsage->configurableAxisCodes();
            if (in_array($this->attributeCode($entry), $keptAxisCodes, true)) {
                $output->writeln(sprintf(
                    '  <comment>Kept %s "%s": other products still use it as a configurable axis.</comment>',
                    $entry['entity_type'],
                    $entry['natural_key']
                ));
                continue;
            }
            if ($this->remove($entry['entity_type'], $entry['entity_id'], $entry['natural_key'])) {
                $removed++;
            }
        }

        foreach ($attributeSets as $entry) {
            if ($this->attributeUsage->productCountInSet((int) $entry['entity_id']) > 0) {
                $keptSetIds[] = $entry['entity_id'];
                $output->writeln(sprintf(
                    '  <comment>Kept attribute set "%s": products outside this profile still use it.</comment>',
                    $entry['natural_key']
                ));
                continue;
            }
            if ($this->remove($entry['entity_type'], $entry['entity_id'], $entry['natural_key'])) {
                $removed++;
            }
        }

        $salesReferences = $this->mergeReferences($salesReferences, $this->residueCleaner->salesReferences($bulkOrderIds));
        $removed += $this->deleteBulkOrders($bulkOrderIds);
        $this->residueCleaner->removeSalesResidue(array_merge($orderIds, $bulkOrderIds), $salesReferences);
        $removed += $this->productImageRemover->remove($productImages);
        $this->residueCleaner->removeProductStock($productSkus, $productIds);
        $this->residueCleaner->removeProductAggregates($productIds);
        $this->residueCleaner->removeEmptyImageCacheDirs();

        // A kept set stays tracked so a later seed reuses it instead of creating a duplicate name.
        $this->tracker->delete($profile, $runId, [EntityTracker::TYPE_ATTRIBUTE_SET => $keptSetIds]);

        if ($touchedStores) {
            // Refresh the in-memory store list so a following generate (--fresh) sees a clean slate,
            // and rebuild the subdomain host map from the surviving stores.
            $this->storeManager->reinitStores();
            $this->hostMap->rebuild();
        }

        $output->writeln(sprintf('<info>Removed %d entities.</info>', $removed));

        return $removed;
    }

    /**
     * The attribute code an attribute, option or swatch row belongs to, null for any other row.
     *
     * @param array{entity_type:string, entity_id:string, natural_key:string} $entry
     * @return string|null
     */
    private function attributeCode(array $entry): ?string
    {
        return match ($entry['entity_type']) {
            EntityTracker::TYPE_ATTRIBUTE, EntityTracker::TYPE_ATTRIBUTE_SWATCH => $entry['natural_key'],
            EntityTracker::TYPE_ATTRIBUTE_OPTION => strstr($entry['natural_key'], '/', true) ?: $entry['natural_key'],
            default => null,
        };
    }

    private function remove(string $type, string $entityId, string $naturalKey): bool
    {
        try {
            switch ($type) {
                case EntityTracker::TYPE_PRODUCT:
                    $this->productRepository->deleteById($naturalKey);
                    return true;
                case EntityTracker::TYPE_CATEGORY:
                    $this->categoryRepository->deleteByIdentifier((int) $entityId);
                    return true;
                case EntityTracker::TYPE_ATTRIBUTE_SET:
                    $this->attributeSetRepository->deleteById((int) $entityId);
                    return true;
                case EntityTracker::TYPE_ATTRIBUTE_GROUP:
                    $this->attributeGroupRepository->deleteById((int) $entityId);
                    return true;
                case EntityTracker::TYPE_ATTRIBUTE:
                    $this->attributeRepository->deleteById($naturalKey); // attribute code
                    return true;
                case EntityTracker::TYPE_ATTRIBUTE_SWATCH:
                    // runs after the added options are gone (newest first), then the dropdown is restored
                    $attribute = $this->attributeRepository->get($naturalKey);
                    $attribute->setData('swatch_input_type', 'dropdown');
                    $this->attributeRepository->save($attribute);
                    return true;
                case EntityTracker::TYPE_ATTRIBUTE_OPTION:
                    // natural key is "<attribute code>/<label>"; the attribute itself is not ours
                    $this->optionManagement->delete(strstr($naturalKey, '/', true) ?: $naturalKey, (int) $entityId);
                    return true;
                case EntityTracker::TYPE_OPTION_STORE_LABEL:
                    $this->storeValues->deleteLabel('option', (int) $entityId);
                    return true;
                case EntityTracker::TYPE_ATTRIBUTE_STORE_LABEL:
                    $this->storeValues->deleteLabel('attribute', (int) $entityId);
                    return true;
                case EntityTracker::TYPE_ORDER:
                    $this->orderRepository->delete($this->orderRepository->get((int) $entityId));
                    return true;
                case EntityTracker::TYPE_CUSTOMER:
                    $this->customerRepository->deleteById((int) $entityId);
                    return true;
                case EntityTracker::TYPE_CMS_PAGE:
                    $this->assetLookupGuard->run(fn () => $this->pageRepository->deleteById($entityId));
                    return true;
                case EntityTracker::TYPE_CMS_BLOCK:
                    $this->assetLookupGuard->run(fn () => $this->blockRepository->deleteById($entityId));
                    return true;
                case EntityTracker::TYPE_STORE_VIEW:
                    return $this->deleteStoreView((int) $entityId);
                case EntityTracker::TYPE_STORE_GROUP:
                    return $this->deleteStoreGroup((int) $entityId);
                case EntityTracker::TYPE_WEBSITE:
                    return $this->deleteWebsite((int) $entityId);
                case EntityTracker::TYPE_ROOT_CATEGORY:
                    if ((int) $entityId <= 2) {
                        return false; // never the root-of-roots (1) or Default Category (2)
                    }
                    $this->categoryRepository->deleteByIdentifier((int) $entityId);
                    return true;
                case EntityTracker::TYPE_TAX_RULE:
                    $this->taxRuleRepository->deleteById((int) $entityId);
                    return true;
                case EntityTracker::TYPE_TAX_RATE:
                    $this->taxRateRepository->deleteById((int) $entityId);
                    return true;
                case EntityTracker::TYPE_TAX_CLASS:
                    return $this->deleteTaxClass((int) $entityId);
                case EntityTracker::TYPE_CURRENCY_RATE:
                    return $this->deleteCurrencyRate($naturalKey);
                default:
                    return $this->extrasRemover->remove($type, $entityId, $naturalKey);
            }
        } catch (NoSuchEntityException) {
            return false; // already gone (e.g. parent category removed its children)
        }
    }

    /**
     * @param array{quotes: int[], shipments: int[], reservations: array<int, array{order_id: int, increment_id: string, skus: string[], stock_ids: int[]}>} $left
     * @param array{quotes: int[], shipments: int[], reservations: array<int, array{order_id: int, increment_id: string, skus: string[], stock_ids: int[]}>} $right
     * @return array{quotes: int[], shipments: int[], reservations: array<int, array{order_id: int, increment_id: string, skus: string[], stock_ids: int[]}>}
     */
    private function mergeReferences(array $left, array $right): array
    {
        return [
            'quotes' => array_merge($left['quotes'], $right['quotes']),
            'shipments' => array_merge($left['shipments'], $right['shipments']),
            'reservations' => array_merge($left['reservations'], $right['reservations']),
        ];
    }

    /**
     * @param int[] $orderIds
     * @return int number removed
     */
    private function deleteBulkOrders(array $orderIds): int
    {
        if ($orderIds === []) {
            return 0;
        }
        $connection = $this->resource->getConnection();
        $orderTable = $this->resource->getTableName('sales_order');
        $gridTable = $this->resource->getTableName('sales_order_grid');
        $removed = 0;
        foreach (array_chunk($orderIds, 1000) as $batch) {
            // items/addresses/payment cascade via FK; sales_order_grid has NO cascade, delete it too.
            $connection->delete($gridTable, ['entity_id IN (?)' => $batch]);
            $removed += (int) $connection->delete($orderTable, ['entity_id IN (?)' => $batch]);
        }

        return $removed;
    }

    private function deleteStoreView(int $storeId): bool
    {
        if ($storeId <= 1) {
            return false; // never admin (0) or the default store view (1)
        }
        $store = $this->storeFactory->create();
        $this->storeResource->load($store, $storeId);
        if (!$store->getId()) {
            return false;
        }
        $this->storeResource->delete($store);
        $this->residueCleaner->removeStoreView($storeId);

        // Drop the store-view-scoped config rows (theme, base_url, name, locale).
        $connection = $this->resource->getConnection();
        $connection->delete(
            $this->resource->getTableName('core_config_data'),
            ['scope = ?' => ScopeInterface::SCOPE_STORES, 'scope_id = ?' => $storeId]
        );

        return true;
    }

    /**
     * A product tax class cannot be removed while products still reference it, and the tracker
     * deletes children before parents, so by the time we get here the profile's products are gone.
     * Anything still pointing at the class belongs to someone else — leave it alone.
     */
    private function deleteTaxClass(int $classId): bool
    {
        $connection = $this->resource->getConnection();
        $inUse = (int) $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('catalog_product_entity_int'), 'COUNT(*)')
                ->where('attribute_id = ?', $this->taxClassAttributeId())
                ->where('value = ?', $classId)
        );

        if ($inUse > 0) {
            return false;
        }

        try {
            $this->taxClassRepository->deleteById($classId);
        } catch (\Magento\Framework\Exception\CouldNotDeleteException) {
            return false; // still referenced by a rule outside this profile
        }

        return true;
    }

    private function taxClassAttributeId(): int
    {
        $connection = $this->resource->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('eav_attribute'), 'attribute_id')
                ->where('attribute_code = ?', 'tax_class_id')
                ->where('entity_type_id = ?', 4) // catalog_product
                ->limit(1)
        );
    }

    /** Natural key is "FROM-TO", e.g. "EUR-GBP". */
    private function deleteCurrencyRate(string $naturalKey): bool
    {
        [$from, $to] = array_pad(explode('-', $naturalKey, 2), 2, '');

        if ($from === '' || $to === '' || $from === $to) {
            return false; // never drop an identity rate
        }

        $connection = $this->resource->getConnection();

        return (int) $connection->delete(
            $this->resource->getTableName('directory_currency_rate'),
            ['currency_from = ?' => $from, 'currency_to = ?' => $to]
        ) > 0;
    }

    private function deleteStoreGroup(int $groupId): bool
    {
        if ($groupId <= 1) {
            return false; // never the default store group (1) or admin (0)
        }
        $group = $this->groupFactory->create();
        $this->groupResource->load($group, $groupId);
        if (!$group->getId()) {
            return false;
        }
        $this->releaseWebsiteDefaultGroup((int) $group->getWebsiteId(), $groupId);
        $this->groupResource->delete($group);

        return true;
    }

    /**
     * A single-store profile makes its group the website default. Hand that back to the website's
     * oldest remaining group first, or the website is left pointing at a group that no longer exists.
     */
    private function releaseWebsiteDefaultGroup(int $websiteId, int $groupId): void
    {
        $connection = $this->resource->getConnection();
        $websiteTable = $this->resource->getTableName('store_website');
        $isDefault = (int) $connection->fetchOne(
            $connection->select()->from($websiteTable, 'default_group_id')->where('website_id = ?', $websiteId)
        ) === $groupId;
        if (!$isDefault) {
            return;
        }

        $fallback = (int) $connection->fetchOne(
            $connection->select()->from($this->resource->getTableName('store_group'), 'MIN(group_id)')
                ->where('website_id = ?', $websiteId)->where('group_id <> ?', $groupId)
        );
        if ($fallback > 0) {
            $connection->update($websiteTable, ['default_group_id' => $fallback], ['website_id = ?' => $websiteId]);
        }
    }

    private function deleteWebsite(int $websiteId): bool
    {
        if ($websiteId <= 1) {
            return false; // never admin (0) or the default website (1)
        }
        $website = $this->websiteFactory->create();
        $this->websiteResource->load($website, $websiteId);
        if (!$website->getId()) {
            return false;
        }
        $this->websiteResource->delete($website);

        // Drop the website-scoped config rows (display currency and anything a profile added).
        $this->resource->getConnection()->delete(
            $this->resource->getTableName('core_config_data'),
            ['scope = ?' => ScopeInterface::SCOPE_WEBSITES, 'scope_id = ?' => $websiteId]
        );

        return true;
    }

    private function enableSecureArea(): void
    {
        if (!$this->registry->registry('isSecureArea')) {
            $this->registry->register('isSecureArea', true);
        }
    }
}

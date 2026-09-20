<?php

declare(strict_types=1);

namespace Siteation\Seed\Model;

use Magento\CatalogRule\Api\CatalogRuleRepositoryInterface;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;
use Magento\MediaGalleryApi\Api\DeleteAssetsByPathsInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface as SalesRuleRepositoryInterface;
use Siteation\Seed\Model\Tracking\EntityTracker;

/**
 * Teardown for the engagement, marketing and content extras, delegated from Cleaner so its
 * constructor does not grow without bound. Same contract: remove exactly the tracked entity,
 * return whether anything was removed, and never touch pre-existing data.
 */
class ExtrasRemover
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly GroupRepositoryInterface $groupRepository,
        private readonly SalesRuleRepositoryInterface $salesRuleRepository,
        private readonly CatalogRuleRepositoryInterface $catalogRuleRepository,
        private readonly DeleteAssetsByPathsInterface $deleteAssetsByPaths,
        private readonly Filesystem $filesystem
    ) {
    }

    public function remove(string $type, string $entityId, string $naturalKey): bool
    {
        try {
            return match ($type) {
                EntityTracker::TYPE_CUSTOMER_GROUP => $this->deleteCustomerGroup((int) $entityId),
                EntityTracker::TYPE_SALES_RULE => $this->deleteViaRepository(
                    fn () => $this->salesRuleRepository->deleteById((int) $entityId)
                ),
                EntityTracker::TYPE_CATALOG_RULE => $this->deleteViaRepository(
                    fn () => $this->catalogRuleRepository->deleteById((int) $entityId)
                ),
                EntityTracker::TYPE_NEWSLETTER_TEMPLATE => $this->deleteRow('newsletter_template', 'template_id', $entityId),
                EntityTracker::TYPE_NEWSLETTER_QUEUE => $this->deleteRow('newsletter_queue', 'queue_id', $entityId),
                EntityTracker::TYPE_NEWSLETTER_SUBSCRIBER => $this->deleteRow('newsletter_subscriber', 'subscriber_id', $entityId),
                EntityTracker::TYPE_SEARCH_TERM => $this->deleteRow('search_query', 'query_id', $entityId),
                EntityTracker::TYPE_SYNONYM_GROUP => $this->deleteRow('search_synonyms', 'group_id', $entityId),
                EntityTracker::TYPE_SITEMAP => $this->deleteRow('sitemap', 'sitemap_id', $entityId),
                EntityTracker::TYPE_GIFT_MESSAGE => $this->deleteRow('gift_message', 'gift_message_id', $entityId),
                EntityTracker::TYPE_VARIABLE => $this->deleteRow('variable', 'variable_id', $entityId),
                EntityTracker::TYPE_MSI_SOURCE => $this->deleteMsiSource($naturalKey),
                EntityTracker::TYPE_MEDIA_ASSET => $this->deleteMediaAsset($naturalKey),
                default => false,
            };
        } catch (\Throwable) {
            return false; // already gone, or held by something outside this profile
        }
    }

    /** @param callable(): void $delete */
    private function deleteViaRepository(callable $delete): bool
    {
        $delete();

        return true;
    }

    /**
     * Customers deleted later in the same clean still reference the group, so they are moved to
     * the default group first; the group row can then go.
     */
    private function deleteCustomerGroup(int $groupId): bool
    {
        if ($groupId <= 3) {
            return false; // never the built-in groups (NOT LOGGED IN, General, Wholesale, Retailer)
        }
        $connection = $this->resource->getConnection();
        $connection->update(
            $this->resource->getTableName('customer_entity'),
            ['group_id' => 1],
            ['group_id = ?' => $groupId]
        );
        $this->groupRepository->deleteById($groupId);

        return true;
    }

    private function deleteRow(string $table, string $idColumn, string $entityId): bool
    {
        $connection = $this->resource->getConnection();

        return (int) $connection->delete(
            $this->resource->getTableName($table),
            [$idColumn . ' = ?' => $entityId]
        ) > 0;
    }

    private function deleteMsiSource(string $sourceCode): bool
    {
        if (in_array($sourceCode, ['default', ''], true)) {
            return false;
        }
        $connection = $this->resource->getConnection();
        $connection->delete(
            $this->resource->getTableName('inventory_source_item'),
            ['source_code = ?' => $sourceCode]
        );

        return (int) $connection->delete(
            $this->resource->getTableName('inventory_source'),
            ['source_code = ?' => $sourceCode]
        ) > 0;
    }

    private function deleteMediaAsset(string $path): bool
    {
        $this->deleteAssetsByPaths->execute([$path]);
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        if ($media->isExist($path)) {
            $media->delete($path);
        }

        return true;
    }
}

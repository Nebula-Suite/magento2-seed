<?php

declare(strict_types=1);

namespace Siteation\Seed\Model;

use Magento\CatalogRule\Api\CatalogRuleRepositoryInterface;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;
use Magento\Integration\Api\IntegrationServiceInterface;
use Magento\MediaGalleryApi\Api\DeleteAssetsByPathsInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface as SalesRuleRepositoryInterface;
use Siteation\Seed\Model\Generator\MediaGenerator;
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
        private readonly Filesystem $filesystem,
        private readonly IntegrationServiceInterface $integrationService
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
                EntityTracker::TYPE_REVIEW => $this->deleteRow('review', 'review_id', $entityId),
                EntityTracker::TYPE_EMAIL_TEMPLATE => $this->deleteRow('email_template', 'template_id', $entityId),
                EntityTracker::TYPE_WIDGET => $this->deleteRow('widget_instance', 'instance_id', $entityId),
                EntityTracker::TYPE_QUOTE => $this->deleteRow('quote', 'entity_id', $entityId),
                EntityTracker::TYPE_ADMIN_USER => $this->deleteAdminUser((int) $entityId),
                EntityTracker::TYPE_ADMIN_ROLE => $this->deleteRow('authorization_role', 'role_id', $entityId),
                EntityTracker::TYPE_INTEGRATION => $this->deleteIntegration((int) $entityId),
                EntityTracker::TYPE_MEDIA_LINK => $this->deleteMediaLink($naturalKey),
                EntityTracker::TYPE_CATEGORY_IMAGE => $this->deleteMediaFile($naturalKey),
                EntityTracker::TYPE_CONFIG => $this->deleteConfig($naturalKey),
                EntityTracker::TYPE_MENU => $this->deleteRow('siteation_nebula_menu', 'entity_id', $entityId),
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

    /**
     * The user's own authorization_role row (type U) does not cascade with the admin_user row,
     * so both go, in that order.
     */
    private function deleteAdminUser(int $userId): bool
    {
        $connection = $this->resource->getConnection();
        $connection->delete(
            $this->resource->getTableName('authorization_role'),
            ['user_id = ?' => $userId, 'user_type = ?' => 2]
        );

        return (int) $connection->delete(
            $this->resource->getTableName('admin_user'),
            ['user_id = ?' => $userId]
        ) > 0;
    }

    /** The service also removes the integration's OAuth consumer; a raw row delete would not. */
    private function deleteIntegration(int $integrationId): bool
    {
        $this->integrationService->delete($integrationId);

        return true;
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

    /**
     * Removes a pub/media symlink or marked seed copy the media phase created; anything else is never touched.
     *
     * @param string $path relative to pub/media
     * @return bool
     */
    private function deleteMediaLink(string $path): bool
    {
        $absolute = rtrim($this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->getAbsolutePath(), '/') . '/' . $path;
        if (is_link($absolute)) {
            return unlink($absolute);
        }
        if (!is_file($absolute . '/' . MediaGenerator::COPY_MARKER)) {
            return false;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        return rmdir($absolute);
    }

    /**
     * Removes a file the seed copied into pub/media; a symlink or directory is never touched.
     *
     * @param string $path relative to pub/media
     * @return bool
     */
    private function deleteMediaFile(string $path): bool
    {
        $absolute = rtrim($this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->getAbsolutePath(), '/') . '/' . $path;
        if (is_link($absolute) || !is_file($absolute)) {
            return false;
        }

        return unlink($absolute);
    }

    /**
     * @param string $key `scope/scopeId/path`, as written by the activation phase
     * @return bool
     */
    private function deleteConfig(string $key): bool
    {
        $parts = explode('/', $key, 3);
        if (count($parts) !== 3) {
            return false;
        }

        [$scope, $scopeId, $path] = $parts;
        $connection = $this->resource->getConnection();

        return $connection->delete($this->resource->getTableName('core_config_data'), [
            'scope = ?' => $scope,
            'scope_id = ?' => (int) $scopeId,
            'path = ?' => $path,
        ]) > 0;
    }
}

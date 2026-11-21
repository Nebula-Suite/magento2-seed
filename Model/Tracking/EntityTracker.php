<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Tracking;

use Magento\Framework\App\ResourceConnection;

/**
 * Records every entity the generator creates and answers idempotency/teardown queries against the
 * siteation_seed_entity table. Teardown reads entries (newest first, i.e. children before
 * parents) and deletes exactly those entities — never SKU-prefix guessing.
 */
class EntityTracker
{
    public const TABLE = 'siteation_seed_entity';

    public const TYPE_ATTRIBUTE = 'attribute';
    public const TYPE_ATTRIBUTE_OPTION = 'attribute_option';
    public const TYPE_ATTRIBUTE_SWATCH = 'attribute_swatch';
    public const TYPE_OPTION_STORE_LABEL = 'option_store_label';
    public const TYPE_ATTRIBUTE_STORE_LABEL = 'attribute_store_label';
    public const TYPE_ATTRIBUTE_SET = 'attribute_set';
    public const TYPE_ATTRIBUTE_GROUP = 'attribute_group';
    public const TYPE_CATEGORY = 'category';
    public const TYPE_PRODUCT = 'product';
    public const TYPE_PRODUCT_ROW = 'product_row';
    public const TYPE_PRODUCT_IMAGES = 'product_images';
    public const TYPE_PRODUCT_STOCK = 'product_stock';
    public const TYPE_CUSTOMER = 'customer';
    public const TYPE_ORDER = 'order';
    public const TYPE_BULK_ORDER = 'bulk_order';
    public const TYPE_CMS_PAGE = 'cms_page';
    public const TYPE_CMS_BLOCK = 'cms_block';
    public const TYPE_STORE_VIEW = 'store_view';
    public const TYPE_WEBSITE = 'website';
    public const TYPE_STORE_GROUP = 'store_group';
    public const TYPE_ROOT_CATEGORY = 'root_category';
    public const TYPE_TAX_RATE = 'tax_rate';
    public const TYPE_TAX_RULE = 'tax_rule';
    public const TYPE_TAX_CLASS = 'tax_class';
    public const TYPE_CURRENCY_RATE = 'currency_rate';
    public const TYPE_CUSTOMER_GROUP = 'customer_group';
    public const TYPE_SALES_RULE = 'sales_rule';
    public const TYPE_CATALOG_RULE = 'catalog_rule';
    public const TYPE_NEWSLETTER_TEMPLATE = 'newsletter_template';
    public const TYPE_NEWSLETTER_QUEUE = 'newsletter_queue';
    public const TYPE_NEWSLETTER_SUBSCRIBER = 'newsletter_subscriber';
    public const TYPE_SEARCH_TERM = 'search_term';
    public const TYPE_SYNONYM_GROUP = 'synonym_group';
    public const TYPE_SITEMAP = 'sitemap';
    public const TYPE_MEDIA_ASSET = 'media_asset';
    public const TYPE_GIFT_MESSAGE = 'gift_message';
    public const TYPE_MSI_SOURCE = 'msi_source';
    public const TYPE_VARIABLE = 'variable';
    public const TYPE_REVIEW = 'review';
    public const TYPE_EMAIL_TEMPLATE = 'email_template';
    public const TYPE_ADMIN_USER = 'admin_user';
    public const TYPE_ADMIN_ROLE = 'admin_role';
    public const TYPE_WIDGET = 'widget';
    public const TYPE_INTEGRATION = 'integration';
    public const TYPE_QUOTE = 'quote';
    public const TYPE_MEDIA_LINK = 'media_link';
    public const TYPE_MEDIA_FILE = 'media_file';
    public const TYPE_CATEGORY_IMAGE = 'category_image';
    public const TYPE_CONFIG = 'config';
    public const TYPE_MENU = 'nebula_menu';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function record(
        string $runId,
        string $profile,
        string $entityType,
        string $entityId,
        string $naturalKey
    ): void {
        $connection = $this->resource->getConnection();
        $connection->insertOnDuplicate(
            $this->table(),
            [
                'run_id' => $runId,
                'profile' => $profile,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'natural_key' => $naturalKey,
            ],
            ['run_id', 'entity_id']
        );
    }

    /** Returns the recorded entity id for a natural key, or null if not yet generated. */
    public function findEntityId(string $profile, string $entityType, string $naturalKey): ?string
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->table(), 'entity_id')
            ->where('profile = ?', $profile)
            ->where('entity_type = ?', $entityType)
            ->where('natural_key = ?', $naturalKey)
            ->limit(1);

        $value = $connection->fetchOne($select);

        return $value === false ? null : (string) $value;
    }

    /**
     * Points a tracked entity at a new natural key, after the seed moved it to another store view.
     *
     * @param string $profile
     * @param string $entityType
     * @param string $entityId
     * @param string $naturalKey
     * @return void
     */
    public function rename(string $profile, string $entityType, string $entityId, string $naturalKey): void
    {
        $this->resource->getConnection()->update(
            $this->table(),
            ['natural_key' => $naturalKey],
            ['profile = ?' => $profile, 'entity_type = ?' => $entityType, 'entity_id = ?' => $entityId]
        );
    }

    /**
     * The hash of the content the seed last wrote to a tracked entity (see ContentHash).
     *
     * @param string $profile
     * @param string $entityType
     * @param string $naturalKey
     * @return string|null null when the entity is untracked or was seeded before hashes were kept
     */
    public function contentHash(string $profile, string $entityType, string $naturalKey): ?string
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->table(), 'content_hash')
            ->where('profile = ?', $profile)
            ->where('entity_type = ?', $entityType)
            ->where('natural_key = ?', $naturalKey)
            ->limit(1);

        $value = $connection->fetchOne($select);

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * @param string $profile
     * @param string $entityType
     * @param string $naturalKey
     * @param string $hash
     */
    public function saveContentHash(string $profile, string $entityType, string $naturalKey, string $hash): void
    {
        $this->resource->getConnection()->update(
            $this->table(),
            ['content_hash' => $hash],
            ['profile = ?' => $profile, 'entity_type = ?' => $entityType, 'natural_key = ?' => $naturalKey]
        );
    }

    /**
     * The profile's entities of one type, in creation order — the stable iteration base for phases
     * that decorate earlier phases' output (translations, wishlists, transactions).
     *
     * @return array<int, array{entity_id:string, natural_key:string}>
     */
    public function entriesOfType(string $profile, string $entityType): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->table(), ['entity_id', 'natural_key'])
            ->where('profile = ?', $profile)
            ->where('entity_type = ?', $entityType)
            ->order('entry_id ASC');

        return $connection->fetchAll($select);
    }

    /**
     * @return array<int, array{entity_type:string, entity_id:string, natural_key:string}>
     *         ordered newest-first (children before parents)
     */
    public function entries(?string $profile, ?string $runId): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->table(), ['entity_type', 'entity_id', 'natural_key'])
            ->order('entry_id DESC');

        if ($profile !== null) {
            $select->where('profile = ?', $profile);
        }
        if ($runId !== null) {
            $select->where('run_id = ?', $runId);
        }

        return $connection->fetchAll($select);
    }

    /**
     * Whether a tracked entity is also recorded by a profile or run outside the one being cleaned.
     *
     * @param string|null $profile
     * @param string|null $runId
     * @param string $entityType
     * @param string $naturalKey
     * @return bool
     */
    public function isTrackedElsewhere(?string $profile, ?string $runId, string $entityType, string $naturalKey): bool
    {
        if ($profile === null && $runId === null) {
            return false;
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->table(), 'COUNT(*)')
            ->where('entity_type = ?', $entityType)
            ->where('natural_key = ?', $naturalKey);

        $inScope = [];
        if ($profile !== null) {
            $inScope[] = $connection->quoteInto('profile = ?', $profile);
        }
        if ($runId !== null) {
            $inScope[] = $connection->quoteInto('run_id = ?', $runId);
        }
        $select->where('NOT (' . implode(' AND ', $inScope) . ')');

        return (int) $connection->fetchOne($select) > 0;
    }

    /**
     * @return string[] profile codes that own entries of the run
     */
    public function profilesOfRun(string $runId): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->distinct()
            ->from($this->table(), ['profile'])
            ->where('run_id = ?', $runId);

        return array_map('strval', $connection->fetchCol($select));
    }

    /**
     * @param string|null $profile
     * @param string|null $runId
     * @param array<string, string[]> $keep entity ids to leave tracked, per entity type
     */
    public function delete(?string $profile, ?string $runId, array $keep = []): void
    {
        $connection = $this->resource->getConnection();
        $where = [];
        if ($profile !== null) {
            $where['profile = ?'] = $profile;
        }
        if ($runId !== null) {
            $where['run_id = ?'] = $runId;
        }

        if ($where === []) {
            return; // refuse to truncate everything by accident
        }

        foreach ($keep as $entityType => $entityIds) {
            if ($entityIds !== []) {
                $where[] = $connection->quoteInto('NOT (entity_type = ?', $entityType)
                    . $connection->quoteInto(' AND entity_id IN (?))', $entityIds);
            }
        }

        $connection->delete($this->table(), $where);
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}

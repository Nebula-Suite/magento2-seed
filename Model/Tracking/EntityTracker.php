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
    public const TYPE_ATTRIBUTE_SET = 'attribute_set';
    public const TYPE_CATEGORY = 'category';
    public const TYPE_PRODUCT = 'product';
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

    public function delete(?string $profile, ?string $runId): void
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

        $connection->delete($this->table(), $where);
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}

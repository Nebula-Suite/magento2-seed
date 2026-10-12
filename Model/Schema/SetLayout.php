<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Schema;

use Magento\Framework\App\ResourceConnection;

/**
 * Read side of a product attribute set: its groups and where each attribute currently sits.
 */
class SetLayout
{
    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * @return array<string, int> group id by lower-cased group name
     */
    public function groupIds(int $setId): array
    {
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchPairs(
            $connection->select()
                ->from($this->resource->getTableName('eav_attribute_group'), ['attribute_group_name', 'attribute_group_id'])
                ->where('attribute_set_id = ?', $setId)
        );

        $ids = [];
        foreach ($rows as $name => $id) {
            $ids[strtolower((string) $name)] = (int) $id;
        }

        return $ids;
    }

    public function defaultGroupId(int $setId): int
    {
        $connection = $this->resource->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('eav_attribute_group'), ['attribute_group_id'])
                ->where('attribute_set_id = ?', $setId)
                ->where('default_id = ?', 1)
        );
    }

    /**
     * @return array<string, int> id of the group holding each attribute of the set, by attribute code
     */
    public function placement(int $setId): array
    {
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchPairs(
            $connection->select()
                ->from(['ea' => $this->resource->getTableName('eav_entity_attribute')], [])
                ->join(
                    ['a' => $this->resource->getTableName('eav_attribute')],
                    'a.attribute_id = ea.attribute_id',
                    ['attribute_code']
                )
                ->columns(['ea.attribute_group_id'])
                ->where('ea.attribute_set_id = ?', $setId)
        );

        return array_map('intval', $rows);
    }
}

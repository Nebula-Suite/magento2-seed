<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Catalog;

use Magento\Framework\App\ResourceConnection;

/**
 * Tells the cleaner whether an attribute or attribute set it created is still in use by catalog
 * data it does not own, e.g. another profile's configurables built on a shared attribute.
 */
class AttributeUsage
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * @return string[] codes of the attributes that are a configurable axis of any remaining product
     */
    public function configurableAxisCodes(): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->distinct()
            ->from(['sa' => $this->resource->getTableName('catalog_product_super_attribute')], [])
            ->join(
                ['a' => $this->resource->getTableName('eav_attribute')],
                'a.attribute_id = sa.attribute_id',
                'attribute_code'
            );

        return array_map('strval', $connection->fetchCol($select));
    }

    public function productCountInSet(int $setId): int
    {
        $connection = $this->resource->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('catalog_product_entity'), 'COUNT(*)')
                ->where('attribute_set_id = ?', $setId)
        );
    }
}

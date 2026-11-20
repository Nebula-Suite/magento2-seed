<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Translation;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;

/**
 * Reads and writes store view scoped catalog values and EAV store labels straight in their tables.
 * Going around the repositories keeps a translation from touching the product's updated_at, which
 * the declared importer hashes to tell seeded products from edited ones.
 */
class StoreValues
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EavConfig $eavConfig,
        private readonly MetadataPool $metadataPool
    ) {
    }

    /**
     * @param string[] $skus
     * @return array<string, int> sku => entity id, for the SKUs that exist
     */
    public function productIds(array $skus): array
    {
        if ($skus === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('catalog_product_entity'), ['sku', 'entity_id'])
            ->where('sku IN (?)', $skus);

        return array_map('intval', $connection->fetchPairs($select));
    }

    /**
     * Values stored at exactly this store view, never the default scope fallback.
     *
     * @param string $entity "product" or "category"
     * @param int $entityId
     * @param int $storeId
     * @param string[] $codes attribute codes
     * @return array<string, string> attribute code => value, absent when the view has no row
     */
    public function read(string $entity, int $entityId, int $storeId, array $codes): array
    {
        $connection = $this->resource->getConnection();
        [$linkField, $linkId] = $this->link($entity, $entityId);
        $values = [];
        foreach ($codes as $code) {
            $attribute = $this->eavConfig->getAttribute($this->entityType($entity), $code);
            if (!$attribute->getId() || $attribute->isStatic()) {
                continue;
            }
            $value = $connection->fetchOne($connection->select()
                ->from($attribute->getBackendTable(), 'value')
                ->where('attribute_id = ?', (int) $attribute->getId())
                ->where($linkField . ' = ?', $linkId)
                ->where('store_id = ?', $storeId));
            if ($value !== false && $value !== null && (string) $value !== '') {
                $values[$code] = (string) $value;
            }
        }

        return $values;
    }

    /**
     * @param string $entity "product" or "category"
     * @param int $entityId
     * @param int $storeId
     * @param array<string, string> $values attribute code => value
     */
    public function write(string $entity, int $entityId, int $storeId, array $values): void
    {
        $connection = $this->resource->getConnection();
        [$linkField, $linkId] = $this->link($entity, $entityId);
        foreach ($values as $code => $value) {
            $attribute = $this->eavConfig->getAttribute($this->entityType($entity), $code);
            if (!$attribute->getId() || $attribute->isStatic()) {
                continue;
            }
            $connection->insertOnDuplicate(
                $attribute->getBackendTable(),
                [
                    'attribute_id' => (int) $attribute->getId(),
                    $linkField => $linkId,
                    'store_id' => $storeId,
                    'value' => $value,
                ],
                ['value']
            );
        }
    }

    /**
     * @param string $attributeCode product attribute code
     * @return int|null attribute id, null when the attribute does not exist
     */
    public function attributeId(string $attributeCode): ?int
    {
        $attribute = $this->eavConfig->getAttribute('catalog_product', $attributeCode);

        return $attribute->getId() ? (int) $attribute->getId() : null;
    }

    /**
     * @param int $attributeId
     * @return array<string, int> admin label => option id
     */
    public function optionIds(int $attributeId): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['o' => $this->resource->getTableName('eav_attribute_option')], [])
            ->join(
                ['v' => $this->resource->getTableName('eav_attribute_option_value')],
                'v.option_id = o.option_id AND v.store_id = 0',
                ['value', 'option_id']
            )
            ->where('o.attribute_id = ?', $attributeId);

        return array_map('intval', $connection->fetchPairs($select));
    }

    /**
     * @param string $kind "option" (option id) or "attribute" (attribute id)
     * @param int $ownerId
     * @param int $storeId
     * @return array{id: int, value: string}|null the label row of that view, null when it has none
     */
    public function readLabel(string $kind, int $ownerId, int $storeId): ?array
    {
        [$table, $idField, $ownerField] = $this->labelTable($kind);
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow($connection->select()
            ->from($table, ['id' => $idField, 'value'])
            ->where($ownerField . ' = ?', $ownerId)
            ->where('store_id = ?', $storeId)
            ->limit(1));

        return is_array($row) ? ['id' => (int) $row['id'], 'value' => (string) $row['value']] : null;
    }

    /**
     * @param string $kind "option" or "attribute"
     * @param int $ownerId
     * @param int $storeId
     * @param string $value
     * @return int id of the label row
     */
    public function writeLabel(string $kind, int $ownerId, int $storeId, string $value): int
    {
        [$table, $idField, $ownerField] = $this->labelTable($kind);
        $connection = $this->resource->getConnection();
        $existing = $this->readLabel($kind, $ownerId, $storeId);
        if ($existing !== null) {
            $connection->update($table, ['value' => $value], [$idField . ' = ?' => $existing['id']]);
            return $existing['id'];
        }
        $connection->insert($table, [$ownerField => $ownerId, 'store_id' => $storeId, 'value' => $value]);

        return (int) $connection->lastInsertId($table);
    }

    /**
     * @param string $kind "option" or "attribute"
     * @param int $labelId
     */
    public function deleteLabel(string $kind, int $labelId): void
    {
        [$table, $idField] = $this->labelTable($kind);
        $this->resource->getConnection()->delete($table, [$idField . ' = ?' => $labelId]);
    }

    /** @return array{0: string, 1: string, 2: string} table, id field, owner field */
    private function labelTable(string $kind): array
    {
        return $kind === 'option'
            ? [$this->resource->getTableName('eav_attribute_option_value'), 'value_id', 'option_id']
            : [$this->resource->getTableName('eav_attribute_label'), 'attribute_label_id', 'attribute_id'];
    }

    private function entityType(string $entity): string
    {
        return $entity === 'category' ? 'catalog_category' : 'catalog_product';
    }

    /**
     * The column EAV value rows join on (row_id on Adobe Commerce) and its value for the entity.
     *
     * @param string $entity
     * @param int $entityId
     * @return array{0: string, 1: int}
     */
    private function link(string $entity, int $entityId): array
    {
        $metadata = $this->metadataPool->getMetadata(
            $entity === 'category' ? CategoryInterface::class : ProductInterface::class
        );
        $linkField = $metadata->getLinkField();
        if ($linkField === $metadata->getIdentifierField()) {
            return [$linkField, $entityId];
        }
        $connection = $this->resource->getConnection();
        $linkId = (int) $connection->fetchOne($connection->select()
            ->from($metadata->getEntityTable(), $linkField)
            ->where($metadata->getIdentifierField() . ' = ?', $entityId)
            ->order($linkField . ' DESC')
            ->limit(1));

        return [$linkField, $linkId];
    }
}

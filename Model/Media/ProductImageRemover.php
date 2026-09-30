<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Media;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;

/**
 * Deletes product image files a declared import copied into pub/media/catalog/product, together with
 * their resized cache copies and the gallery rows product deletion leaves orphaned. Runs after the
 * products are gone; a file still linked to any product is kept.
 */
class ProductImageRemover
{
    private const GALLERY = 'catalog_product_entity_media_gallery';
    private const GALLERY_TO_ENTITY = 'catalog_product_entity_media_gallery_value_to_entity';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Filesystem $filesystem
    ) {
    }

    /**
     * @param string[] $files paths as stored in the gallery, e.g. /b/p/bp-001.webp
     * @return int number of files removed
     */
    public function remove(array $files): int
    {
        $connection = $this->resource->getConnection();
        $gallery = $this->resource->getTableName(self::GALLERY);
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);

        $removed = 0;
        foreach (array_unique($files) as $file) {
            $valueIds = $connection->fetchCol(
                $connection->select()->from($gallery, 'value_id')->where('value = ?', $file)
            );
            $linked = $valueIds === [] ? 0 : (int) $connection->fetchOne(
                $connection->select()
                    ->from($this->resource->getTableName(self::GALLERY_TO_ENTITY), 'COUNT(*)')
                    ->where('value_id IN (?)', $valueIds)
            );
            if ($linked > 0) {
                continue;
            }

            if ($valueIds !== []) {
                $connection->delete($gallery, ['value_id IN (?)' => $valueIds]);
            }

            $relative = 'catalog/product/' . ltrim($file, '/');
            if ($media->isExist($relative)) {
                $media->delete($relative);
                $removed++;
            }
            foreach (glob($media->getAbsolutePath('catalog/product/cache') . '/*/' . ltrim($file, '/')) ?: [] as $resized) {
                unlink($resized);
            }
        }

        return $removed;
    }
}

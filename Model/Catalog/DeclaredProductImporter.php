<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Catalog;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem\Directory\ReadFactory;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\ImportExport\Model\Import\Source\CsvFactory;
use Magento\ImportExport\Model\ImportFactory;
use Siteation\Seed\Model\Generator\MediaGenerator;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Declared catalog mode: imports the products a profile ships as a Magento ImportExport CSV instead
 * of generating them. products.json:
 *
 *   { "mode": "declared", "file": "products.csv", "images_dir": "pub/media/import/seed/<code>" }
 *
 * `images_dir` is relative to the Magento root and defaults to the media phase's link when the
 * profile has a media archive. Every SKU, every category the import creates under the profile's
 * root category, and every image file it copies is tracked, so clean removes exactly those.
 */
class DeclaredProductImporter
{
    private const SKU_BATCH = 500;

    public function __construct(
        private readonly ImportFactory $importFactory,
        private readonly CsvFactory $csvFactory,
        private readonly ReadFactory $readFactory,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker
    ) {
    }

    /**
     * @param RunContext $context
     * @param array<string, mixed> $config the profile's products section
     * @param OutputInterface $output
     */
    public function import(RunContext $context, array $config, OutputInterface $output): void
    {
        $profile = $context->profile;
        $code = $profile->getCode();
        $file = $profile->resolveFile((string) ($config['file'] ?? 'products.csv'));
        if (!is_file($file)) {
            throw new \RuntimeException(sprintf('Declared products file %s not found.', $file));
        }

        $skus = $this->readSkus($file);
        $this->guardForeignSkus($code, $skus);

        $rootCategoryId = $context->getStore()?->rootCategoryId;
        $categoriesBefore = $rootCategoryId !== null ? $this->categoryIdsUnder($rootCategoryId) : [];

        $import = $this->importFactory->create();
        $import->setData([
            'entity' => 'catalog_product',
            'behavior' => Import::BEHAVIOR_APPEND,
            Import::FIELD_NAME_VALIDATION_STRATEGY => ProcessingErrorAggregatorInterface::VALIDATION_STRATEGY_STOP_ON_ERROR,
            Import::FIELD_NAME_ALLOWED_ERROR_COUNT => 0,
            Import::FIELD_NAME_IMG_FILE_DIR => $this->imagesDir($context, $config),
        ]);

        $source = $this->csvFactory->create([
            'file' => basename($file),
            'directory' => $this->readFactory->create(dirname($file)),
        ]);

        if (!$import->validateSource($source)) {
            throw new \RuntimeException('Declared products are invalid: ' . $this->errors($import));
        }
        if (!$import->importSource() || $import->getErrorAggregator()->hasToBeTerminated()) {
            throw new \RuntimeException('Declared product import failed: ' . $this->errors($import));
        }
        $import->invalidateIndex();

        $ids = $this->productIds($skus);
        foreach ($skus as $sku) {
            if (isset($ids[$sku])) {
                $this->tracker->record($context->runId, $code, EntityTracker::TYPE_PRODUCT, (string) $ids[$sku], $sku);
            }
        }

        $newCategories = 0;
        if ($rootCategoryId !== null) {
            foreach (array_diff($this->categoryIdsUnder($rootCategoryId), $categoriesBefore) as $categoryId) {
                $this->tracker->record($context->runId, $code, EntityTracker::TYPE_CATEGORY, (string) $categoryId, 'import:' . $categoryId);
                $newCategories++;
            }
        }

        $images = $this->galleryFiles(array_values($ids));
        foreach ($images as $image) {
            $this->tracker->record($context->runId, $code, EntityTracker::TYPE_MEDIA_FILE, $image, $image);
        }

        $output->writeln(sprintf(
            '  <info>%d declared products imported, %d categories created, %d image files.</info>',
            count($ids),
            $newCategories,
            count($images)
        ));
    }

    /**
     * @param string $file
     * @return string[] SKUs in file order
     */
    private function readSkus(string $file): array
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Cannot read %s.', $file));
        }

        $header = fgetcsv($handle, null, ',', '"', '\\');
        $column = is_array($header) ? array_search('sku', $header, true) : false;
        if ($column === false) {
            fclose($handle);
            throw new \RuntimeException(sprintf('%s has no "sku" column.', $file));
        }

        $skus = [];
        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $sku = trim((string) ($row[$column] ?? ''));
            if ($sku !== '') {
                $skus[$sku] = true; // store view rows repeat the SKU
            }
        }
        fclose($handle);

        return array_map('strval', array_keys($skus));
    }

    /**
     * Refuses to import over products this profile did not create: clean would delete them.
     *
     * @param string $code
     * @param string[] $skus
     */
    private function guardForeignSkus(string $code, array $skus): void
    {
        $tracked = array_column($this->tracker->entriesOfType($code, EntityTracker::TYPE_PRODUCT), 'natural_key');
        $foreign = array_diff(array_keys($this->productIds($skus)), $tracked);
        if ($foreign !== []) {
            throw new \RuntimeException(sprintf(
                '%d declared SKUs already exist outside profile "%s" (for example %s); refusing to take them over.',
                count($foreign),
                $code,
                implode(', ', array_slice($foreign, 0, 5))
            ));
        }
    }

    /**
     * @param RunContext $context
     * @param array<string, mixed> $config
     * @return string images directory relative to the Magento root, or '' for Magento's default
     */
    private function imagesDir(RunContext $context, array $config): string
    {
        if (isset($config['images_dir'])) {
            return (string) $config['images_dir'];
        }

        return $context->profile->get('media') !== null
            ? 'pub/media/' . MediaGenerator::IMPORT_LINK_PREFIX . $context->profile->getCode()
            : '';
    }

    /**
     * @param string[] $skus
     * @return array<string, int> sku => entity id, for the SKUs that exist
     */
    private function productIds(array $skus): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_product_entity');

        $ids = [];
        foreach (array_chunk($skus, self::SKU_BATCH) as $batch) {
            $ids += array_map('intval', $connection->fetchPairs(
                $connection->select()->from($table, ['sku', 'entity_id'])->where('sku IN (?)', $batch)
            ));
        }

        return $ids;
    }

    /**
     * @param int $rootCategoryId
     * @return int[]
     */
    private function categoryIdsUnder(int $rootCategoryId): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_category_entity');
        $path = (string) $connection->fetchOne(
            $connection->select()->from($table, 'path')->where('entity_id = ?', $rootCategoryId)
        );
        if ($path === '') {
            return [];
        }

        return array_map('intval', $connection->fetchCol(
            $connection->select()->from($table, 'entity_id')->where('path LIKE ?', $path . '/%')->order('entity_id ASC')
        ));
    }

    /**
     * @param int[] $productIds
     * @return string[] gallery file paths of those products
     */
    private function galleryFiles(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $files = [];
        foreach (array_chunk($productIds, self::SKU_BATCH) as $batch) {
            $select = $connection->select()
                ->distinct()
                ->from(['g' => $this->resource->getTableName('catalog_product_entity_media_gallery')], 'value')
                ->join(
                    ['e' => $this->resource->getTableName('catalog_product_entity_media_gallery_value_to_entity')],
                    'e.value_id = g.value_id',
                    []
                )
                ->where('e.entity_id IN (?)', $batch);
            foreach ($connection->fetchCol($select) as $file) {
                $files[(string) $file] = true;
            }
        }

        return array_map('strval', array_keys($files));
    }

    private function errors(Import $import): string
    {
        $messages = [];
        foreach ($import->getErrorAggregator()->getAllErrors() as $error) {
            $row = $error->getRowNumber();
            $messages[] = ($row !== null ? 'row ' . ($row + 1) . ': ' : '') . $error->getErrorMessage();
            if (count($messages) === 10) {
                break;
            }
        }

        return $messages !== [] ? implode('; ', $messages) : 'no detail reported';
    }
}

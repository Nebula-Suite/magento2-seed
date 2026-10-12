<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Catalog;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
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
 *   { "mode": "declared", "file": "products.csv", "images_dir": "pub/media/import/seed/<code>",
 *     "positions": { "<Root>/<Category>": ["SKU-1", "SKU-2"] } }
 *
 * `positions` ranks the listed SKUs first, in the given order, in the category at that path (the CSV
 * import has no position column); products not listed follow in their default order.
 * `images_dir` is relative to the Magento root and defaults to the media phase's link when the
 * profile has a media archive. The profile needs a store section, and every CSV category path must
 * start with its root category, so whatever the import creates sits under a root clean removes.
 * SKUs are tracked before the import runs and ids, categories and image files after it, even when
 * it fails, so a half finished import is still cleanable and a rerun is not refused.
 * A rerun imports only the SKUs that do not exist yet, so merchant edits to seeded products survive a
 * re-seed, except that an existing configurable is linked to the new children it lists;
 * `seed:generate --fresh` cleans the profile first and reimports everything.
 * Attribute options the import adds to existing attributes are not tracked and survive clean.
 * WebP images are converted first (see WebpImageConverter) into var/, removed after the import.
 */
class DeclaredProductImporter
{
    private const SKU_BATCH = 500;
    private const CATEGORY_SEPARATOR = ',';
    private const WORK_DIR_PREFIX = 'seed-import-';

    public function __construct(
        private readonly ImportFactory $importFactory,
        private readonly CsvFactory $csvFactory,
        private readonly ReadFactory $readFactory,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly WebpImageConverter $webpConverter,
        private readonly DirectoryList $directoryList
    ) {
    }

    /**
     * @param RunContext $context
     * @param array<string, mixed> $config the profile's products section
     * @param OutputInterface $output
     */
    public function import(RunContext $context, array $config, OutputInterface $output): void
    {
        $file = $context->profile->resolveFile((string) ($config['file'] ?? 'products.csv'));
        if (!is_file($file)) {
            throw new \RuntimeException(sprintf('Declared products file %s not found.', $file));
        }

        $this->importFile($context, $file, $config, $output);
    }

    /**
     * Imports one ImportExport CSV the same way a declared file is: guarded, tracked and cleanable.
     *
     * @param RunContext $context
     * @param string $file absolute path of the CSV
     * @param array<string, mixed> $config the profile's products section
     * @param OutputInterface $output
     */
    public function importFile(
        RunContext $context,
        string $file,
        array $config,
        OutputInterface $output
    ): void {
        $profile = $context->profile;
        $code = $profile->getCode();
        $store = $context->getStore();
        if ($store === null) {
            throw new \RuntimeException('Declared products need the profile to create its own store (store.json).');
        }

        ['skus' => $declared, 'categories' => $categoryPaths] = $this->readCsv($file);
        $existing = array_keys($this->productIds($declared));
        $this->guardForeignSkus($code, $existing);
        $this->guardCategoryRoot($store->rootCategoryId, $categoryPaths);

        $skus = array_values(array_diff($declared, $existing));
        if ($skus === []) {
            $output->writeln(sprintf(
                '  <info>%d declared products already exist; nothing imported.</info>',
                count($existing)
            ));
            return;
        }

        foreach ($skus as $sku) {
            $this->tracker->record($context->runId, $code, EntityTracker::TYPE_PRODUCT, '', $sku);
        }
        $categoriesBefore = $this->categoryIdsUnder($store->rootCategoryId);
        $importDataBefore = $this->lastImportDataId();

        $imagesDir = $this->imagesDir($context, $config);
        $workDir = $this->directoryList->getPath(DirectoryList::VAR_DIR) . '/' . self::WORK_DIR_PREFIX . $context->runId;
        try {
            if ($existing !== []) {
                $file = $this->withoutSkus($file, $existing, $skus, $workDir . '/new');
            }
            $converted = $this->webpConverter->convert($file, $this->absolute($imagesDir), $workDir);
            if ($converted !== null) {
                $file = $converted;
                $imagesDir = $this->relative($workDir . '/' . WebpImageConverter::IMAGES_SUBDIR);
            }

            $import = $this->importFactory->create();
            $import->setData([
                'entity' => 'catalog_product',
                'behavior' => Import::BEHAVIOR_APPEND,
                Import::FIELD_NAME_VALIDATION_STRATEGY => ProcessingErrorAggregatorInterface::VALIDATION_STRATEGY_STOP_ON_ERROR,
                Import::FIELD_NAME_ALLOWED_ERROR_COUNT => 0,
                Import::FIELD_NAME_IMG_FILE_DIR => $imagesDir,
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
            if ($existing === []) {
                $this->applyPositions($store->rootCategoryId, (array) ($config['positions'] ?? []));
            }
        } finally {
            $this->removeDir($workDir);
            $tracked = $this->trackCreated($context, $skus, $store->rootCategoryId, $categoriesBefore);
            $this->removeImportData($importDataBefore, $output);
        }

        $output->writeln(sprintf(
            '  <info>%d declared products imported (%d already existed), %d categories created, %d image files.</info>',
            $tracked['products'],
            count($existing),
            $tracked['categories'],
            $tracked['images']
        ));
    }

    /**
     * Records what the import actually created, keyed so clean can find it again.
     *
     * @param RunContext $context
     * @param string[] $skus
     * @param int $rootCategoryId
     * @param int[] $categoriesBefore
     * @return array{products: int, categories: int, images: int}
     */
    private function trackCreated(RunContext $context, array $skus, int $rootCategoryId, array $categoriesBefore): array
    {
        $code = $context->profile->getCode();

        $ids = $this->productIds($skus);
        foreach ($skus as $sku) {
            if (isset($ids[$sku])) {
                $this->tracker->record($context->runId, $code, EntityTracker::TYPE_PRODUCT, (string) $ids[$sku], $sku);
            }
        }

        $newCategories = array_diff($this->categoryIdsUnder($rootCategoryId), $categoriesBefore);
        foreach ($newCategories as $categoryId) {
            $this->tracker->record($context->runId, $code, EntityTracker::TYPE_CATEGORY, (string) $categoryId, 'import:' . $categoryId);
        }

        // Gallery paths can outgrow the 64 character entity_id column; clean reads the natural key.
        $images = $this->galleryFiles(array_values($ids));
        foreach ($images as $image) {
            $this->tracker->record($context->runId, $code, EntityTracker::TYPE_MEDIA_FILE, sha1($image), $image);
        }

        return ['products' => count($ids), 'categories' => count($newCategories), 'images' => count($images)];
    }

    /**
     * @param int $rootCategoryId
     * @param array<string, string[]> $positions category path (starting with the root name) => SKUs in order
     */
    private function applyPositions(int $rootCategoryId, array $positions): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_category_product');

        foreach ($positions as $path => $skus) {
            $categoryId = $this->categoryIdByPath($rootCategoryId, (string) $path);
            if ($categoryId === null) {
                throw new \RuntimeException(sprintf('Positions category "%s" does not exist.', $path));
            }

            $ids = $this->productIds(array_map('strval', $skus));
            $rank = 0;
            $rows = [];
            foreach ($skus as $sku) {
                if (isset($ids[$sku])) {
                    $rows[] = ['category_id' => $categoryId, 'product_id' => $ids[$sku], 'position' => ++$rank];
                }
            }
            if ($rows === []) {
                continue;
            }

            $connection->update(
                $table,
                ['position' => $rank + 1],
                ['category_id = ?' => $categoryId, 'product_id NOT IN (?)' => array_column($rows, 'product_id')]
            );
            $connection->insertOnDuplicate($table, $rows, ['position']);
        }
    }

    /**
     * @param int $rootCategoryId
     * @param string $path category names from the root down, joined by "/"
     * @return int|null
     */
    private function categoryIdByPath(int $rootCategoryId, string $path): ?int
    {
        $connection = $this->resource->getConnection();
        $entity = $this->resource->getTableName('catalog_category_entity');
        $name = $this->resource->getTableName('catalog_category_entity_varchar');
        $attribute = $this->resource->getTableName('eav_attribute');
        $entityType = $this->resource->getTableName('eav_entity_type');

        $nameAttributeId = (int) $connection->fetchOne(
            $connection->select()->from(['a' => $attribute], 'attribute_id')
                ->join(['t' => $entityType], 't.entity_type_id = a.entity_type_id', [])
                ->where('t.entity_type_code = ?', 'catalog_category')
                ->where('a.attribute_code = ?', 'name')
        );

        $currentId = $rootCategoryId;
        foreach (array_slice(explode('/', $path), 1) as $segment) {
            $found = $connection->fetchOne(
                $connection->select()->from(['e' => $entity], 'entity_id')
                    ->join(['n' => $name], 'n.entity_id = e.entity_id AND n.store_id = 0', [])
                    ->where('e.parent_id = ?', $currentId)
                    ->where('n.attribute_id = ?', $nameAttributeId)
                    ->where('n.value = ?', trim($segment))
            );
            if ($found === false) {
                return null;
            }
            $currentId = (int) $found;
        }

        return $currentId;
    }

    private function lastImportDataId(): int
    {
        $connection = $this->resource->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()->from($this->resource->getTableName('importexport_importdata'), 'MAX(id)')
        );
    }

    /**
     * Deletes the processed import bunches this run added. A failure only leaves rows behind, so it
     * must not hide the import's own exception.
     *
     * @param int $lastIdBefore highest importexport_importdata id before this run's import
     * @param OutputInterface $output
     */
    private function removeImportData(int $lastIdBefore, OutputInterface $output): void
    {
        try {
            $this->resource->getConnection()->delete(
                $this->resource->getTableName('importexport_importdata'),
                ['id > ?' => $lastIdBefore, 'is_processed = ?' => 1]
            );
        } catch (\Throwable $e) {
            $output->writeln(sprintf('  <comment>Import data rows left behind: %s</comment>', $e->getMessage()));
        }
    }

    /**
     * @param string $file
     * @return array{skus: string[], categories: string[]} SKUs in file order and distinct category paths
     */
    private function readCsv(string $file): array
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
        $categoryColumn = array_search('categories', $header, true);

        $skus = [];
        $categories = [];
        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $sku = trim((string) ($row[$column] ?? ''));
            if ($sku !== '') {
                $skus[$sku] = true; // store view rows repeat the SKU
            }
            if ($categoryColumn === false) {
                continue;
            }
            foreach (explode(self::CATEGORY_SEPARATOR, (string) ($row[$categoryColumn] ?? '')) as $path) {
                if (trim($path) !== '') {
                    $categories[trim($path)] = true;
                }
            }
        }
        fclose($handle);

        return [
            'skus' => array_map('strval', array_keys($skus)),
            'categories' => array_map('strval', array_keys($categories)),
        ];
    }

    /**
     * Refuses category paths outside the profile's root: the import would create them under another
     * root, where nothing tracks them.
     *
     * @param int $rootCategoryId
     * @param string[] $paths
     */
    private function guardCategoryRoot(int $rootCategoryId, array $paths): void
    {
        if ($paths === []) {
            return;
        }

        $rootName = (string) $this->categoryRepository->get($rootCategoryId, 0)->getName();
        $outside = array_filter(
            $paths,
            static fn (string $path): bool => trim(explode('/', $path, 2)[0]) !== $rootName
        );
        if ($outside !== []) {
            throw new \RuntimeException(sprintf(
                '%d CSV category paths do not start with the profile root "%s" (for example %s).',
                count($outside),
                $rootName,
                implode(', ', array_slice($outside, 0, 3))
            ));
        }
    }

    /**
     * @param string $code
     * @param string[] $existing declared SKUs already in the catalog
     */
    private function guardForeignSkus(string $code, array $existing): void
    {
        $tracked = array_column($this->tracker->entriesOfType($code, EntityTracker::TYPE_PRODUCT), 'natural_key');
        $foreign = array_diff($existing, $tracked);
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
     * Copies the CSV without the rows of the given SKUs, store view rows included. An existing
     * configurable that lists a new child keeps one row cut down to its type and variations, so the
     * import links the child without rewriting anything else on the parent.
     *
     * @param string $file
     * @param string[] $skus
     * @param string[] $newSkus
     * @param string $dir target directory, kept apart from the WebP converter's output
     * @return string path of the copy, with the same base name
     */
    private function withoutSkus(string $file, array $skus, array $newSkus, string $dir): string
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Cannot create %s.', $dir));
        }
        $target = $dir . '/' . basename($file);
        $in = fopen($file, 'rb');
        $out = fopen($target, 'wb');
        if ($in === false || $out === false) {
            throw new \RuntimeException(sprintf('Cannot copy %s to %s.', $file, $target));
        }

        $header = (array) fgetcsv($in, null, ',', '"', '\\');
        $column = (int) array_search('sku', $header, true);
        fputcsv($out, $header, ',', '"', '\\');
        $skip = array_flip($skus);
        $linkColumns = array_filter([
            'sku' => $column,
            'product_type' => array_search('product_type', $header, true),
            'configurable_variations' => array_search('configurable_variations', $header, true),
        ], static fn (int|string|false $index): bool => $index !== false);
        $lastSku = '';
        while (($row = fgetcsv($in, null, ',', '"', '\\')) !== false) {
            $sku = trim((string) ($row[$column] ?? ''));
            $isStoreViewRow = $sku === '';
            $lastSku = $isStoreViewRow ? $lastSku : $sku;
            if (!isset($skip[$lastSku])) {
                fputcsv($out, $row, ',', '"', '\\');
                continue;
            }
            if (!$isStoreViewRow && isset($linkColumns['configurable_variations'])
                && $this->listsAny((string) ($row[$linkColumns['configurable_variations']] ?? ''), $newSkus)
            ) {
                $cut = array_fill(0, count($header), '');
                foreach ($linkColumns as $index) {
                    $cut[$index] = $row[$index] ?? '';
                }
                fputcsv($out, $cut, ',', '"', '\\');
            }
        }
        fclose($in);
        fclose($out);

        return $target;
    }

    /**
     * @param string $variations a configurable_variations cell: "sku=A,color=Red|sku=B,color=Blue"
     * @param string[] $skus
     * @return bool whether the cell lists any of the SKUs
     */
    private function listsAny(string $variations, array $skus): bool
    {
        preg_match_all('/(?:^|\|)\s*sku=([^,|]+)/', $variations, $matches);

        return array_intersect(array_map('trim', $matches[1]), $skus) !== [];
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

    private function absolute(string $rootRelative): string
    {
        return $this->directoryList->getRoot() . '/' . ($rootRelative !== '' ? $rootRelative : 'pub/media/import');
    }

    private function relative(string $absolute): string
    {
        return ltrim(substr($absolute, strlen($this->directoryList->getRoot())), '/');
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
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

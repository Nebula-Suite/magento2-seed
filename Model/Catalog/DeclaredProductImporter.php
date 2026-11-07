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
use Siteation\Seed\Model\Tracking\ContentHash;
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
 * A rerun imports the SKUs that do not exist yet and reimports an existing one only while it is
 * untouched: its CSV rows changed since the seed last wrote them and its updated_at is the one the
 * seed saw after that import. Stock columns are left out of a reimport and so are unchanged image
 * columns, so merchant quantities and galleries survive; stock edits in the CSV reach untouched source
 * items through StockReseeder. An existing configurable that lists a new
 * child is linked to it with one row cut down to its type and variations, unless it is reimported
 * itself. Shops seeded before hashes were kept are left alone; `seed:generate --fresh` cleans the
 * profile first and reimports everything.
 * Attribute options the import adds to existing attributes are not tracked and survive clean.
 * WebP images are converted first (see WebpImageConverter) into var/, removed after the import.
 */
class DeclaredProductImporter
{
    private const SKU_BATCH = 500;
    private const CATEGORY_SEPARATOR = ',';
    private const WORK_DIR_PREFIX = 'seed-import-';
    private const DEFAULT_ROOT = 'Default Category';

    /** Columns of Magento's stock import (core defaults plus MSI), left out of a reimport. */
    private const STOCK_COLUMNS = [
        'qty', 'min_qty', 'use_config_min_qty', 'min_sale_qty', 'use_config_min_sale_qty', 'max_sale_qty',
        'use_config_max_sale_qty', 'is_qty_decimal', 'backorders', 'use_config_backorders', 'notify_stock_qty',
        'use_config_notify_stock_qty', 'enable_qty_increments', 'use_config_enable_qty_inc', 'qty_increments',
        'use_config_qty_increments', 'is_in_stock', 'manage_stock', 'use_config_manage_stock', 'low_stock_date',
        'stock_status_changed_auto', 'is_decimal_divided', 'quantity_and_stock_status', 'source_code',
    ];

    /** Gallery columns; blank cells are ignored by an append import, so they are blanked when unchanged. */
    private const IMAGE_COLUMNS = [
        'base_image', 'small_image', 'thumbnail_image', 'swatch_image', 'additional_images',
        'base_image_label', 'small_image_label', 'thumbnail_image_label', 'swatch_image_label',
        'additional_image_labels',
    ];

    public function __construct(
        private readonly ImportFactory $importFactory,
        private readonly CsvFactory $csvFactory,
        private readonly ReadFactory $readFactory,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly WebpImageConverter $webpConverter,
        private readonly DirectoryList $directoryList,
        private readonly StockReseeder $stockReseeder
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

        ['skus' => $declared, 'categories' => $categoryPaths, 'hashes' => $hashes] = $this->readCsv($file);
        $existing = array_keys($this->productIds($declared));
        $this->guardForeignSkus($code, $existing);
        $rootName = (string) $this->categoryRepository->get($store->rootCategoryId, 0)->getName();
        $this->guardCategoryRoot($rootName, $this->withRoot($categoryPaths, $rootName));

        $skus = array_values(array_diff($declared, $existing));
        $reimport = $this->changedSkus($code, $existing, $hashes);
        $reimported = array_map('strval', array_keys($reimport));
        $declaredStock = $this->stockReseeder->declared($file);
        $stockPlan = $this->stockReseeder->plan($code, $existing, $declaredStock);
        if ($stockPlan['unknown'] !== []) {
            $output->writeln(sprintf(
                '  <comment>Stock for unknown source code(s) %s skipped.</comment>',
                implode(', ', $stockPlan['unknown'])
            ));
        }
        if ($skus === [] && $reimport === []) {
            $this->reseedStock($context, $stockPlan, $existing, [], $declaredStock);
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
            $file = $this->rewriteRoot($file, $rootName, $workDir . '/root');
            if ($skus !== []) {
                $newFile = $existing === [] && !str_starts_with($file, $workDir)
                    ? $file
                    : $this->copyRows($file, $workDir . '/new', array_flip($skus), [], [], array_flip($reimported), $skus);
                $this->runImport($newFile, $imagesDir, $workDir);
                if ($existing === []) {
                    $this->applyPositions($store->rootCategoryId, (array) ($config['positions'] ?? []));
                }
            }
            if ($reimport !== []) {
                $unchangedImages = array_flip(array_keys(array_filter($reimport, static fn (bool $changed): bool => !$changed)));
                $rowsFile = $this->copyRows(
                    $file,
                    $workDir . '/reimport/rows',
                    array_flip($reimported),
                    self::STOCK_COLUMNS,
                    $unchangedImages
                );
                $this->runImport($rowsFile, $imagesDir, $workDir . '/reimport');
            }
        } finally {
            $this->removeDir($workDir);
            $tracked = $this->trackCreated($context, $skus, $store->rootCategoryId, $categoriesBefore, $reimported);
            $this->removeImportData($importDataBefore, $output);
        }
        $this->saveHashes($context, array_merge($skus, $reimported), $hashes);
        $this->reseedStock($context, $stockPlan, $existing, $skus, $declaredStock);

        $output->writeln(sprintf(
            '  <info>%d declared products imported (%d already existed, %d reimported), %d categories created, %d image files.</info>',
            $tracked['products'],
            count($existing),
            count($reimport),
            $tracked['categories'],
            $tracked['images']
        ));
    }

    /**
     * Runs one ImportExport pass over a CSV, converting WebP images first.
     *
     * @param string $file
     * @param string $imagesDir images directory relative to the Magento root, or ''
     * @param string $workDir where the WebP converter puts its output
     */
    private function runImport(string $file, string $imagesDir, string $workDir): void
    {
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
    }

    /**
     * Existing declared SKUs the seed may bring up to date: the CSV rows changed since the seed last
     * wrote them and the product was not saved by anyone else since (see ContentHash). A SKU seeded
     * before hashes were kept has nothing to compare against and is left alone.
     *
     * @param string $code
     * @param string[] $existing
     * @param array<string, array{row: string, images: string}> $hashes
     * @return array<string, bool> sku => whether its image columns changed too
     */
    private function changedSkus(string $code, array $existing, array $hashes): array
    {
        $stored = [];
        foreach ($existing as $sku) {
            $product = $this->tracker->contentHash($code, EntityTracker::TYPE_PRODUCT, $sku);
            $row = $this->tracker->contentHash($code, EntityTracker::TYPE_PRODUCT_ROW, $sku);
            if ($product !== null && $row !== null && isset($hashes[$sku])) {
                $stored[$sku] = ['product' => $product, 'row' => $row];
            }
        }
        if ($stored === []) {
            return [];
        }

        $changed = [];
        $updatedAt = $this->updatedAt(array_keys($stored));
        foreach ($stored as $sku => $hash) {
            if (!isset($updatedAt[$sku])) {
                continue;
            }
            $decision = ContentHash::decide(
                $hash['product'],
                ContentHash::of(['row' => $hash['row'], 'updated_at' => $updatedAt[$sku]]),
                ContentHash::of(['row' => $hashes[$sku]['row'], 'updated_at' => $updatedAt[$sku]])
            );
            if ($decision === ContentHash::UPDATE) {
                $images = $this->tracker->contentHash($code, EntityTracker::TYPE_PRODUCT_IMAGES, $sku);
                $changed[$sku] = $images !== $hashes[$sku]['images'];
            }
        }

        return $changed;
    }

    /**
     * Brings the stock of untouched existing products up to the CSV and remembers the stock the
     * import gave the new ones.
     *
     * @param RunContext $context
     * @param array{write: array<string, array<string, array{quantity: float|null, status: int|null}>>, adopt: string[], unknown: string[]} $plan
     * @param string[] $existing
     * @param string[] $created SKUs this run imported
     * @param array<string, array<string, array{quantity: float|null, status: int|null}>> $declaredStock
     */
    private function reseedStock(RunContext $context, array $plan, array $existing, array $created, array $declaredStock): void
    {
        $code = $context->profile->getCode();
        if ($plan['write'] !== [] || $plan['adopt'] !== []) {
            $this->stockReseeder->apply($context->runId, $code, $plan, $this->productIds($existing));
        }
        if ($created !== [] && $declaredStock !== []) {
            $this->stockReseeder->remember($context->runId, $code, $this->productIds($created), $declaredStock);
        }
    }

    /**
     * Remembers what the seed wrote, read after the import so its own saves count as its own.
     *
     * @param RunContext $context
     * @param string[] $skus
     * @param array<string, array{row: string, images: string}> $hashes
     */
    private function saveHashes(RunContext $context, array $skus, array $hashes): void
    {
        $code = $context->profile->getCode();
        $ids = $this->productIds($skus);
        $updatedAt = $this->updatedAt($skus);
        foreach ($skus as $sku) {
            if (!isset($ids[$sku], $updatedAt[$sku], $hashes[$sku])) {
                continue;
            }
            foreach ([
                EntityTracker::TYPE_PRODUCT_ROW => $hashes[$sku]['row'],
                EntityTracker::TYPE_PRODUCT_IMAGES => $hashes[$sku]['images'],
            ] as $type => $hash) {
                $this->tracker->record($context->runId, $code, $type, (string) $ids[$sku], $sku);
                $this->tracker->saveContentHash($code, $type, $sku, $hash);
            }
            $this->tracker->saveContentHash(
                $code,
                EntityTracker::TYPE_PRODUCT,
                $sku,
                ContentHash::of(['row' => $hashes[$sku]['row'], 'updated_at' => $updatedAt[$sku]])
            );
        }
    }

    /**
     * @param string[] $skus
     * @return array<string, string> sku => updated_at, for the SKUs that exist
     */
    private function updatedAt(array $skus): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_product_entity');

        $times = [];
        foreach (array_chunk($skus, self::SKU_BATCH) as $batch) {
            $times += $connection->fetchPairs(
                $connection->select()->from($table, ['sku', 'updated_at'])->where('sku IN (?)', $batch)
            );
        }

        return array_map('strval', $times);
    }

    /**
     * Records what the import actually created, keyed so clean can find it again.
     *
     * @param RunContext $context
     * @param string[] $skus
     * @param int $rootCategoryId
     * @param int[] $categoriesBefore
     * @param string[] $reimported existing SKUs the run imported again, whose new gallery files are tracked too
     * @return array{products: int, categories: int, images: int}
     */
    private function trackCreated(
        RunContext $context,
        array $skus,
        int $rootCategoryId,
        array $categoriesBefore,
        array $reimported = []
    ): array {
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
        $imageIds = $reimported === [] ? $ids : $ids + $this->productIds($reimported);
        $images = $this->galleryFiles(array_values($imageIds));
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
     * @return array{skus: string[], categories: string[], hashes: array<string, array{row: string, images: string}>}
     *     SKUs in file order, distinct category paths, and per SKU the hash of its rows without stock
     *     columns and the hash of its image columns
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
        $stock = array_flip(self::STOCK_COLUMNS);
        $images = array_flip(self::IMAGE_COLUMNS);

        $skus = [];
        $categories = [];
        $rows = [];
        $imageCells = [];
        $lastSku = '';
        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $sku = trim((string) ($row[$column] ?? ''));
            if ($sku !== '') {
                $skus[$sku] = true; // store view rows repeat the SKU
            }
            $lastSku = $sku !== '' ? $sku : $lastSku;
            foreach ($header as $index => $name) {
                if (isset($stock[$name])) {
                    continue;
                }
                $rows[$lastSku][] = [$name, (string) ($row[$index] ?? '')];
                if (isset($images[$name])) {
                    $imageCells[$lastSku][] = [$name, (string) ($row[$index] ?? '')];
                }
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

        $hashes = [];
        foreach (array_keys($skus) as $sku) {
            $hashes[(string) $sku] = [
                'row' => ContentHash::of(['rows' => (string) json_encode($rows[$sku] ?? [])]),
                'images' => ContentHash::of(['rows' => (string) json_encode($imageCells[$sku] ?? [])]),
            ];
        }

        return [
            'skus' => array_map('strval', array_keys($skus)),
            'categories' => array_map('strval', array_keys($categories)),
            'hashes' => $hashes,
        ];
    }

    /**
     * Refuses category paths outside the profile's root: the import would create them under another
     * root, where nothing tracks them.
     *
     * @param string $rootName
     * @param string[] $paths
     */
    private function guardCategoryRoot(string $rootName, array $paths): void
    {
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
     * Swaps a leading "Default Category" for the profile's root, so shared CSVs stay root-agnostic.
     *
     * @param string[] $paths
     * @param string $rootName
     * @return string[]
     */
    private function withRoot(array $paths, string $rootName): array
    {
        return array_map(fn (string $path): string => $this->replaceRoot($path, $rootName), $paths);
    }

    /**
     * @param string $path
     * @param string $rootName
     * @return string
     */
    private function replaceRoot(string $path, string $rootName): string
    {
        $parts = explode('/', $path, 2);
        if (trim($parts[0]) !== self::DEFAULT_ROOT) {
            return $path;
        }

        return $rootName . (isset($parts[1]) ? '/' . $parts[1] : '');
    }

    /**
     * Copies the CSV with its category paths rewritten to the profile's root.
     *
     * @param string $file
     * @param string $rootName
     * @param string $dir where the copy goes
     * @return string the copy, or $file itself when no path needs rewriting
     */
    private function rewriteRoot(string $file, string $rootName, string $dir): string
    {
        if ($rootName === self::DEFAULT_ROOT) {
            return $file;
        }
        $in = fopen($file, 'rb');
        if ($in === false) {
            throw new \RuntimeException(sprintf('Cannot read %s.', $file));
        }
        $header = (array) fgetcsv($in, null, ',', '"', '\\');
        $column = array_search('categories', $header, true);
        $rows = [];
        $changed = false;
        while (($row = fgetcsv($in, null, ',', '"', '\\')) !== false) {
            if ($column !== false && isset($row[$column])) {
                $cell = implode(self::CATEGORY_SEPARATOR, array_map(
                    fn (string $path): string => $this->replaceRoot($path, $rootName),
                    explode(self::CATEGORY_SEPARATOR, $row[$column])
                ));
                $changed = $changed || $cell !== $row[$column];
                $row[$column] = $cell;
            }
            $rows[] = $row;
        }
        fclose($in);
        if (!$changed) {
            return $file;
        }

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Cannot create %s.', $dir));
        }
        $target = $dir . '/' . basename($file);
        $out = fopen($target, 'wb');
        if ($out === false) {
            throw new \RuntimeException(sprintf('Cannot write %s.', $target));
        }
        foreach ([$header, ...$rows] as $row) {
            fputcsv($out, $row, ',', '"', '\\');
        }
        fclose($out);

        return $target;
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
     * Copies the CSV with only the rows of the given SKUs, store view rows included. An existing
     * configurable that lists a new child keeps one row cut down to its type and variations, so the
     * import links the child without rewriting anything else on the parent.
     *
     * @param string $file
     * @param string $dir target directory, kept apart from the WebP converter's output
     * @param array<string, mixed> $include SKUs to keep, as keys
     * @param string[] $dropColumns columns left out of the copy
     * @param array<string, mixed> $blankImages SKUs, as keys, whose image cells are emptied
     * @param array<string, mixed> $unlinked SKUs, as keys, that never get a link only row
     * @param string[] $newSkus SKUs being created, whose configurable parents get a link only row
     * @return string path of the copy, with the same base name
     */
    private function copyRows(
        string $file,
        string $dir,
        array $include,
        array $dropColumns = [],
        array $blankImages = [],
        array $unlinked = [],
        array $newSkus = []
    ): string {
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
        $drop = array_flip(array_keys(array_intersect($header, $dropColumns)));
        $imageIndexes = array_flip(array_keys(array_intersect($header, self::IMAGE_COLUMNS)));
        $keep = static fn (array $cells): array => array_values(array_diff_key($cells, $drop));
        fputcsv($out, $keep($header), ',', '"', '\\');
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
            if (!isset($include[$lastSku])) {
                if ($newSkus !== [] && !$isStoreViewRow && !isset($unlinked[$lastSku])
                    && isset($linkColumns['configurable_variations'])
                    && $this->listsAny((string) ($row[$linkColumns['configurable_variations']] ?? ''), $newSkus)
                ) {
                    $cut = array_fill(0, count($header), '');
                    foreach ($linkColumns as $index) {
                        $cut[$index] = $row[$index] ?? '';
                    }
                    fputcsv($out, $keep($cut), ',', '"', '\\');
                }
                continue;
            }
            if (isset($blankImages[$lastSku])) {
                $row = array_replace($row, array_map(static fn (): string => '', array_intersect_key($row, $imageIndexes)));
            }
            fputcsv($out, $keep($row), ',', '"', '\\');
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

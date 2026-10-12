<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Catalog;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Bulk catalog mode for load benchmarks: grows a profile's catalog to thousands of simple products
 * through Magento's ImportExport, never through the product repository. products.json:
 *
 *   { "mode": "bulk", "count": 1000, "chunk": 5000, "attribute_set": "...", "price": [5, 500],
 *     "select_attributes": ["bench_brand"], "multiselect_attributes": ["bench_tag"],
 *     "multiselect_max": 3, "second_category_share": 0.2,
 *     "large_category": { "url_key": "...", "share": 0.3 } }
 *
 * `seed:generate --products=N` overrides `count`. Products spread over the leaf categories, with one
 * optional large category taking `share` of them, so a single big anchor category exists. Select and
 * multiselect values are picked from the options the profile's attributes.json declares for that code.
 * Each chunk is written as its own CSV under var/ and imported by {@see DeclaredProductImporter}, so
 * tracking, guards and teardown are the declared mode's. Products have no images.
 *
 * A category node in categories.json may carry `"match": {"<attribute code>": "<option label>"}`. Such a
 * category-scale category takes no share of the spread above: a product joins it when it carries every
 * listed value (a multiselect matches when the value is one of its picks). Membership is therefore a
 * pure function of the product's attributes, which is what a rule on that category would select.
 *
 * Fires `siteation_seed_bulk_products_imported` (context, count) once the catalog is in, the hook for
 * phases that hang on the grown catalog. When category-scale categories exist it then fires
 * `siteation_seed_category_scale_imported` (context, categories: url_key => match), the hook for writing
 * rules onto them.
 */
class BulkProductImporter
{
    public const EVENT_IMPORTED = 'siteation_seed_bulk_products_imported';
    public const EVENT_SCALE_IMPORTED = 'siteation_seed_category_scale_imported';

    private const DEFAULT_CHUNK = 5000;
    private const WORK_DIR_PREFIX = 'seed-bulk-';

    public function __construct(
        private readonly DeclaredProductImporter $importer,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly DirectoryList $directoryList,
        private readonly ManagerInterface $eventManager,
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
        $store = $context->getStore();
        if ($store === null) {
            throw new \RuntimeException('Bulk products need the profile to create its own store (store.json).');
        }

        $count = $context->productCount ?? (int) ($config['count'] ?? 0);
        if ($count < 1) {
            $output->writeln('  <comment>Bulk products: count is 0; skipping catalog.</comment>');
            return;
        }

        $rootName = (string) $this->categoryRepository->get($store->rootCategoryId, 0)->getName();
        $names = $this->currentNames($context->profile->getCode());
        $rows = $this->rows($context, $config, $count, $rootName, $names);
        $header = $this->header($config);
        $chunk = max(1, (int) ($config['chunk'] ?? self::DEFAULT_CHUNK));
        $workDir = $this->directoryList->getPath(DirectoryList::VAR_DIR) . '/' . self::WORK_DIR_PREFIX . $context->runId;
        if (!is_dir($workDir) && !mkdir($workDir, 0775, true) && !is_dir($workDir)) {
            throw new \RuntimeException(sprintf('Cannot create %s.', $workDir));
        }

        $imported = 0;
        $started = microtime(true);
        try {
            while ($imported < $count) {
                $file = sprintf('%s/products-%06d.csv', $workDir, $imported);
                $written = $this->writeChunk($file, $header, $rows, $chunk);
                if ($written === 0) {
                    break;
                }
                $this->importer->importFile($context, $file, $config, $output);
                unlink($file);
                $imported += $written;
                $output->writeln(sprintf(
                    '  <info>Bulk products: %d of %d (%ds).</info>',
                    $imported,
                    $count,
                    (int) round(microtime(true) - $started)
                ));
            }
        } finally {
            array_map('unlink', glob($workDir . '/*') ?: []);
            @rmdir($workDir);
        }

        $this->eventManager->dispatch(self::EVENT_IMPORTED, ['context' => $context, 'count' => $imported]);

        $scale = array_column($this->scaleCategories($context->profile->getCategories(), $rootName, $names), 'match', 'url_key');
        if ($scale !== []) {
            $this->eventManager->dispatch(self::EVENT_SCALE_IMPORTED, ['context' => $context, 'categories' => $scale]);
        }
    }

    /**
     * CSV rows, one per product, in a stable order for a given profile, seed and count.
     *
     * @param RunContext $context
     * @param array<string, mixed> $config
     * @param int $count
     * @param string $rootName name of the profile's root category
     * @param array<string, string> $names current category names by seed key path, where a merchant renamed one
     * @return \Generator<int, array<string, string>>
     */
    public function rows(RunContext $context, array $config, int $count, string $rootName, array $names = []): \Generator
    {
        $profile = $context->profile;
        $random = $context->sub('bulk-products');
        $leaves = $this->leafPaths($profile->getCategories(), $rootName, $names);
        if ($leaves === []) {
            throw new \RuntimeException('Bulk products need at least one category in categories.json.');
        }

        $weights = $this->categoryWeights(array_keys($leaves), $leaves, (array) ($config['large_category'] ?? []));
        $secondShare = (float) ($config['second_category_share'] ?? 0.0);
        $options = $this->optionsByCode($profile->getAttributes());
        $selects = array_map('strval', (array) ($config['select_attributes'] ?? []));
        $multis = array_map('strval', (array) ($config['multiselect_attributes'] ?? []));
        $multiMax = max(1, (int) ($config['multiselect_max'] ?? 3));
        [$priceMin, $priceMax] = [(int) ($config['price'][0] ?? 5), (int) ($config['price'][1] ?? 500)];
        $set = (string) ($config['attribute_set'] ?? 'Default');
        $code = $profile->getCode();
        $paths = array_values($leaves);
        $scale = $this->scaleCategories($profile->getCategories(), $rootName, $names);

        for ($i = 1; $i <= $count; $i++) {
            $primary = $this->weightedIndex($random, $weights);
            $categories = [$paths[$primary]];
            if ($secondShare > 0 && count($paths) > 1 && $random->float() < $secondShare) {
                $second = $random->range(0, count($paths) - 1);
                if ($second !== $primary) {
                    $categories[] = $paths[$second];
                }
            }

            $sku = sprintf('sd-%s-%06d', $code, $i);
            $row = [
                'sku' => $sku,
                'name' => sprintf('%s %s %06d', $this->word($random, 'adjectives', $config), $this->word($random, 'nouns', $config), $i),
                'product_type' => 'simple',
                'attribute_set_code' => $set,
                'product_websites' => 'base',
                'price' => number_format($random->range($priceMin * 100, $priceMax * 100) / 100, 2, '.', ''),
                'qty' => (string) $random->range(5, 500),
                'is_in_stock' => '1',
                'url_key' => $sku,
                'categories' => implode(',', $categories),
                'visibility' => 'Catalog, Search',
                'product_online' => '1',
                'weight' => '1',
                'tax_class_name' => 'Taxable Goods',
            ];
            foreach ($selects as $attribute) {
                $row[$attribute] = (string) $random->pick($options[$attribute]);
            }
            foreach ($multis as $attribute) {
                $row[$attribute] = implode(',', $this->pickMany($random, $options[$attribute], $random->range(1, $multiMax)));
            }

            $row['categories'] = implode(',', array_merge($categories, $this->matchingScaleCategories($scale, $row)));

            yield $row;
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return string[]
     */
    public function header(array $config): array
    {
        return array_merge(
            [
                'sku', 'name', 'product_type', 'attribute_set_code', 'product_websites', 'price', 'qty',
                'is_in_stock', 'url_key', 'categories', 'visibility', 'product_online', 'weight', 'tax_class_name',
            ],
            array_map('strval', (array) ($config['select_attributes'] ?? [])),
            array_map('strval', (array) ($config['multiselect_attributes'] ?? []))
        );
    }

    /**
     * @param string $file
     * @param string[] $header
     * @param \Generator<int, array<string, string>> $rows consumed up to $limit rows
     * @param int $limit
     * @return int rows written
     */
    private function writeChunk(string $file, array $header, \Generator $rows, int $limit): int
    {
        $handle = fopen($file, 'wb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Cannot write %s.', $file));
        }
        fputcsv($handle, $header, ',', '"', '\\');

        $written = 0;
        while ($written < $limit && $rows->valid()) {
            $row = $rows->current();
            fputcsv($handle, array_map(static fn (string $column): string => $row[$column] ?? '', $header), ',', '"', '\\');
            $rows->next();
            $written++;
        }
        fclose($handle);

        return $written;
    }

    /**
     * The names the profile's tracked categories carry now, which differ from categories.json once renamed.
     *
     * @param string $profileCode
     * @return array<string, string> seed key path => current name
     */
    private function currentNames(string $profileCode): array
    {
        $names = [];
        foreach ($this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_CATEGORY) as $entry) {
            try {
                $names[$entry['natural_key']] = (string) $this->categoryRepository->get((int) $entry['entity_id'], 0)->getName();
            } catch (NoSuchEntityException) {
                continue;
            }
        }

        return $names;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param string $rootName
     * @param array<string, string> $names
     * @param string $parentPath
     * @param string $parentKey
     * @return array<string, string> leaf url_key path => CSV category path starting with the root name
     */
    private function leafPaths(array $nodes, string $rootName, array $names, string $parentPath = '', string $parentKey = ''): array
    {
        $leaves = [];
        foreach ($nodes as $node) {
            $key = $parentKey . '/' . (string) ($node['url_key'] ?? '');
            $namePath = ($parentPath !== '' ? $parentPath : $rootName) . '/' . ($names[$key] ?? (string) ($node['name'] ?? ''));
            if (!empty($node['match'])) {
                continue;
            }
            if (is_array($node['children'] ?? null) && $node['children'] !== []) {
                $leaves += $this->leafPaths($node['children'], $rootName, $names, $namePath, $key);
            } else {
                $leaves[(string) ($node['url_key'] ?? $namePath)] = $namePath;
            }
        }

        return $leaves;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param string $rootName
     * @param array<string, string> $names
     * @param string $parentPath
     * @param string $parentKey
     * @return array<int, array{url_key: string, path: string, match: array<string, string>}>
     */
    private function scaleCategories(array $nodes, string $rootName, array $names, string $parentPath = '', string $parentKey = ''): array
    {
        $found = [];
        foreach ($nodes as $node) {
            $key = $parentKey . '/' . (string) ($node['url_key'] ?? '');
            $namePath = ($parentPath !== '' ? $parentPath : $rootName) . '/' . ($names[$key] ?? (string) ($node['name'] ?? ''));
            if (!empty($node['match'])) {
                $found[] = [
                    'url_key' => (string) ($node['url_key'] ?? $namePath),
                    'path' => $namePath,
                    'match' => array_map('strval', (array) $node['match']),
                ];
            }
            if (is_array($node['children'] ?? null)) {
                $found = array_merge($found, $this->scaleCategories($node['children'], $rootName, $names, $namePath, $key));
            }
        }

        return $found;
    }

    /**
     * @param array<int, array{url_key: string, path: string, match: array<string, string>}> $scale
     * @param array<string, string> $row
     * @return string[] category paths of the scale categories the row's attribute values satisfy
     */
    private function matchingScaleCategories(array $scale, array $row): array
    {
        $paths = [];
        foreach ($scale as $category) {
            foreach ($category['match'] as $code => $label) {
                if (!in_array($label, explode(',', $row[$code] ?? ''), true)) {
                    continue 2;
                }
            }
            $paths[] = $category['path'];
        }

        return $paths;
    }

    /**
     * @param string[] $urlKeys
     * @param array<string, string> $leaves
     * @param array<string, mixed> $large
     * @return float[] weight per leaf, in leaf order, summing to 1
     */
    private function categoryWeights(array $urlKeys, array $leaves, array $large): array
    {
        $share = isset($large['url_key'], $large['share']) ? min(0.95, max(0.0, (float) $large['share'])) : 0.0;
        $anchor = array_search((string) ($large['url_key'] ?? ''), $urlKeys, true);
        if ($anchor === false || $share === 0.0 || count($leaves) < 2) {
            return array_fill(0, count($leaves), 1 / count($leaves));
        }

        $rest = (1 - $share) / (count($leaves) - 1);

        return array_map(static fn (int $index): float => $index === $anchor ? $share : $rest, array_keys($urlKeys));
    }

    /**
     * @param float[] $weights
     */
    private function weightedIndex(SeededRandom $random, array $weights): int
    {
        $point = $random->float();
        $sum = 0.0;
        foreach ($weights as $index => $weight) {
            $sum += $weight;
            if ($point < $sum) {
                return $index;
            }
        }

        return count($weights) - 1;
    }

    /**
     * @param array<string, mixed> $attributes the profile's attributes.json
     * @return array<string, string[]> option labels by attribute code
     */
    private function optionsByCode(array $attributes): array
    {
        $options = [];
        foreach ((array) ($attributes['definitions'] ?? []) as $definition) {
            $labels = array_map(
                static fn (mixed $option): string => is_array($option) ? (string) ($option['label'] ?? '') : (string) $option,
                (array) ($definition['options'] ?? [])
            );
            if ($labels !== []) {
                $options[(string) ($definition['code'] ?? '')] = $labels;
            }
        }

        return $options;
    }

    /**
     * @param string[] $pool
     * @return string[] distinct picks
     */
    private function pickMany(SeededRandom $random, array $pool, int $howMany): array
    {
        $picked = [];
        for ($attempt = 0; $attempt < $howMany * 3 && count($picked) < min($howMany, count($pool)); $attempt++) {
            $picked[(string) $random->pick($pool)] = true;
        }

        return array_map('strval', array_keys($picked));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function word(SeededRandom $random, string $key, array $config): string
    {
        $defaults = ['adjectives' => ['Classic', 'Modern', 'Compact', 'Premium'], 'nouns' => ['Item', 'Piece', 'Set']];

        return (string) $random->pick((array) (($config[$key] ?? []) ?: $defaults[$key]));
    }
}

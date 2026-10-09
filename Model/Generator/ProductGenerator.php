<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\ConfigurableProduct\Helper\Product\Options\Factory as ConfigurableOptionsFactory;
use Magento\Eav\Api\AttributeSetRepositoryInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Store\Model\StoreManagerInterface;
use Siteation\Seed\Model\Catalog\BulkProductImporter;
use Siteation\Seed\Model\Catalog\DeclaredProductImporter;
use Siteation\Seed\Model\Image\ImageAssigner;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Catalog phase. Three modes selected by products.json "mode":
 *  - "simple"       (default): one simple product per slot (Phase 0 behaviour, used by the demo profile).
 *  - "configurable": a configurable parent per slot with axis children (e.g. shoe_size x color) on a
 *                    named attribute set, built via the configurable extension-attributes API.
 *  - "declared":     the profile's own ImportExport CSV, see {@see DeclaredProductImporter}.
 *  - "bulk":         thousands of generated simples through the same import, see {@see BulkProductImporter}.
 *
 * Programmatic (not CSV import) on purpose: full control, real error messages, idempotency via the
 * tracker, and clean teardown. Volume goes through the import modes instead. Children are
 * created and tracked before their parent, so newest-first teardown removes the parent first.
 */
class ProductGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly ProductInterfaceFactory $productFactory,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductAttributeRepositoryInterface $attributeRepository,
        private readonly AttributeSetRepositoryInterface $attributeSetRepository,
        private readonly ConfigurableOptionsFactory $configurableOptionsFactory,
        private readonly CategoryLinkManagementInterface $categoryLinkManagement,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly EavConfig $eavConfig,
        private readonly ImageAssigner $imageAssigner,
        private readonly EntityTracker $tracker,
        private readonly DeclaredProductImporter $declaredImporter,
        private readonly BulkProductImporter $bulkImporter
    ) {
    }

    public function label(): string
    {
        return 'catalog';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = $context->profile->getProducts();
        if (($config['mode'] ?? null) === 'declared') {
            $this->declaredImporter->import($context, $config, $output);
            return;
        }
        if (($config['mode'] ?? null) === 'bulk') {
            $this->bulkImporter->import($context, $config, $output);
            return;
        }

        if ($config === [] || (int) ($config['per_category'] ?? 0) < 1) {
            $output->writeln('  <comment>No product config; skipping catalog.</comment>');
            return;
        }

        $mode = (string) ($config['mode'] ?? 'simple');
        if ($mode === 'configurable') {
            $this->generateConfigurable($context, $config, $output);
        } else {
            $this->generateSimple($context, $config, $output);
        }
    }

    // ---------------------------------------------------------------- configurable mode

    /** @param array<string, mixed> $config */
    private function generateConfigurable(RunContext $context, array $config, OutputInterface $output): void
    {
        $profileCode = $context->profile->getCode();
        $websiteIds = $this->targetWebsiteIds($context);
        $attributeSetId = $this->resolveAttributeSetId((string) ($config['attribute_set'] ?? ''));
        $perCategory = (int) $config['per_category'];
        $priceMin = (int) ($config['price'][0] ?? 49);
        $priceMax = (int) ($config['price'][1] ?? 249);

        // Resolve axis options (label => optionId), intersected with the attribute's real options.
        $axes = $this->resolveAxes((array) ($config['axes'] ?? []), $output);
        if ($axes === []) {
            $output->writeln('  <error>No usable configurable axes resolved; skipping.</error>');
            return;
        }
        $fixed = $this->resolveFixedAttributes((array) ($config['fixed_attributes'] ?? []));

        $brands = (array) ($config['brands'] ?? ['House']);
        $adjectives = (array) ($config['adjectives'] ?? ['Classic']);
        $nouns = (array) ($config['nouns'] ?? ['Shoe']);
        $defaultTag = (string) ($config['image_tag'] ?? '');
        $tagByCategory = (array) ($config['image_tag_by_category'] ?? []);

        $parents = 0;
        $children = 0;
        foreach ($this->leafCategories($context->profile->getCategories()) as $path => $urlKey) {
            $categoryId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CATEGORY, $path);
            if ($categoryId === null) {
                continue;
            }

            $tag = (string) ($tagByCategory[$urlKey] ?? $defaultTag);
            $random = $context->sub('products:' . $path);
            for ($i = 1; $i <= $perCategory; $i++) {
                $parentSku = sprintf('sd-%s-%s-%d', $profileCode, $urlKey, $i);
                if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_PRODUCT, $parentSku) !== null) {
                    continue; // idempotent: whole group already exists
                }

                $name = sprintf(
                    '%s %s %s',
                    $random->pick($brands),
                    $random->pick($adjectives),
                    $random->pick($nouns)
                );
                $basePrice = (float) $random->range($priceMin, $priceMax);
                $fixedValues = $this->pickFixed($fixed, $random); // [code => optionId]

                [$childIds, $childCount] = $this->createChildren(
                    $context,
                    $parentSku,
                    $name,
                    $basePrice,
                    $axes,
                    $fixedValues,
                    $attributeSetId,
                    $websiteIds,
                    $tag
                );
                $children += $childCount;

                $this->createParent(
                    $context,
                    $parentSku,
                    $name,
                    $basePrice,
                    $axes,
                    $fixedValues,
                    $childIds,
                    $attributeSetId,
                    $websiteIds,
                    (int) $categoryId,
                    $tag,
                    $random
                );
                $parents++;
            }
        }

        $output->writeln(sprintf('  <info>%d configurable products (%d variations) created.</info>', $parents, $children));
    }

    /**
     * @param array<string, array<int, string>> $axes label maps per axis: [code => [optionId => label]]
     * @param array<string, int> $fixedValues
     * @param int[] $websiteIds
     * @return array{0: int[], 1: int} child ids and count
     */
    private function createChildren(
        RunContext $context,
        string $parentSku,
        string $name,
        float $basePrice,
        array $axes,
        array $fixedValues,
        int $attributeSetId,
        array $websiteIds,
        string $tag
    ): array {
        $profileCode = $context->profile->getCode();
        $childIds = [];
        $count = 0;

        foreach ($this->cartesian($axes) as $combo) { // each combo: [code => optionId]
            // Build SKU/name suffix from option LABELS (not ids) so SKUs are stable across databases,
            // where reused attributes (e.g. color) carry install-specific option ids.
            $labelParts = [];
            foreach ($combo as $code => $optionId) {
                $labelParts[] = $axes[$code][$optionId];
            }
            $suffix = implode('-', array_map([$this, 'slug'], $labelParts));
            $sku = $parentSku . '-' . $suffix;

            $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_PRODUCT, $sku);
            if ($existing !== null) {
                $childIds[] = (int) $existing;
                continue;
            }

            $child = $this->productFactory->create();
            $child->setSku($sku)
                ->setName($name . ' (' . implode(' ', $labelParts) . ')')
                ->setData('url_key', $sku)
                ->setAttributeSetId($attributeSetId)
                ->setTypeId('simple')
                ->setPrice($basePrice)
                ->setStatus(Status::STATUS_ENABLED)
                ->setVisibility(Visibility::VISIBILITY_NOT_VISIBLE)
                ->setWebsiteIds($websiteIds)
                ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);

            foreach ($combo as $code => $optionId) {
                $child->setData($code, $optionId);
            }
            foreach ($fixedValues as $code => $optionId) {
                $child->setData($code, $optionId);
            }

            // Per-colour image so switching the colour swatch updates the preview. Keyed by colour
            // label only, so all sizes of one colour share the same image.
            if ($tag !== '') {
                $colourKey = isset($combo['color'], $axes['color'][$combo['color']])
                    ? $axes['color'][$combo['color']]
                    : $suffix;
                $this->attachImages($child, $tag, $parentSku . ':' . $colourKey, false);
            }

            $childId = (int) $this->productRepository->save($child)->getId();
            $childIds[] = $childId;
            $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_PRODUCT, (string) $childId, $sku);
            $count++;
        }

        return [$childIds, $count];
    }

    /**
     * @param array<string, array<int, string>> $axes
     * @param array<string, int> $fixedValues
     * @param int[] $childIds
     * @param int[] $websiteIds
     */
    private function createParent(
        RunContext $context,
        string $parentSku,
        string $name,
        float $basePrice,
        array $axes,
        array $fixedValues,
        array $childIds,
        int $attributeSetId,
        array $websiteIds,
        int $categoryId,
        string $tag,
        \Siteation\Seed\Model\Random\SeededRandom $random
    ): void {
        $profileCode = $context->profile->getCode();

        $product = $this->productFactory->create();
        $product->setSku($parentSku)
            ->setName($name)
            ->setData('url_key', $parentSku)
            ->setAttributeSetId($attributeSetId)
            ->setTypeId('configurable')
            ->setPrice($basePrice)
            ->setStatus(Status::STATUS_ENABLED)
            ->setVisibility(Visibility::VISIBILITY_BOTH)
            ->setWebsiteIds($websiteIds)
            ->setData('short_description', $this->shortDescription($name, $random))
            ->setData('description', $this->description($name, $random))
            ->setStockData(['use_config_manage_stock' => 0, 'is_in_stock' => 1]);

        foreach ($fixedValues as $code => $optionId) {
            $product->setData($code, $optionId);
        }

        if ($tag !== '') {
            $this->attachImages($product, $tag, $parentSku, true);
        }

        $configurableOptions = $this->configurableOptionsFactory->create($this->buildOptionsData($axes));
        $extension = $product->getExtensionAttributes();
        $extension->setConfigurableProductOptions($configurableOptions);
        $extension->setConfigurableProductLinks($childIds);
        $product->setExtensionAttributes($extension);

        $saved = $this->productRepository->save($product);
        $this->categoryLinkManagement->assignProductToCategories($parentSku, [$categoryId]);
        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_PRODUCT,
            (string) $saved->getId(),
            $parentSku
        );
    }

    /**
     * @param array<string, array<int, string>> $axes
     * @return array<int, array<string, mixed>>
     */
    private function buildOptionsData(array $axes): array
    {
        $data = [];
        foreach ($axes as $code => $optionMap) {
            $attribute = $this->attributeRepository->get($code);
            $values = [];
            foreach (array_keys($optionMap) as $optionId) {
                $values[] = ['value_index' => (int) $optionId];
            }
            $data[] = [
                'attribute_id' => (int) $attribute->getAttributeId(),
                'code' => $code,
                'label' => $attribute->getDefaultFrontendLabel(),
                'values' => $values,
            ];
        }

        return $data;
    }

    // ---------------------------------------------------------------- simple mode (demo)

    /** @param array<string, mixed> $config */
    private function generateSimple(RunContext $context, array $config, OutputInterface $output): void
    {
        $priceMin = (int) ($config['price'][0] ?? 10);
        $priceMax = (int) ($config['price'][1] ?? 100);
        $perCategory = (int) $config['per_category'];

        // Naming: either a real-data name pool (optionally per category, varied with a suffix such as a
        // vintage) or the simple adjective+noun fallback.
        $adjectives = (array) ($config['adjectives'] ?? ['Classic']);
        $nouns = (array) ($config['nouns'] ?? ['Item']);
        $namePool = (array) ($config['name_pool'] ?? []);
        $namePoolByCategory = (array) ($config['name_pool_by_category'] ?? []);
        $nameSuffixes = (array) ($config['name_suffixes'] ?? []);

        $defaultTag = (string) ($config['image_tag'] ?? '');
        $tagByCategory = (array) ($config['image_tag_by_category'] ?? []);

        $websiteIds = $this->targetWebsiteIds($context);
        $attributeSetId = $this->resolveAttributeSetId((string) ($config['attribute_set'] ?? ''));
        $fixed = $this->resolveFixedAttributes((array) ($config['fixed_attributes'] ?? []));
        $profileCode = $context->profile->getCode();

        $created = 0;
        foreach ($this->leafCategories($context->profile->getCategories()) as $path => $urlKey) {
            $categoryId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CATEGORY, $path);
            if ($categoryId === null) {
                continue;
            }

            $tag = (string) ($tagByCategory[$urlKey] ?? $defaultTag);
            $pool = (array) ($namePoolByCategory[$urlKey] ?? $namePool);
            $random = $context->sub('products:' . $path);

            for ($i = 1; $i <= $perCategory; $i++) {
                $name = $this->composeSimpleName($pool, $nameSuffixes, $adjectives, $nouns, $i, $random);
                $sku = sprintf('sd-%s-%s-%d', $profileCode, $urlKey, $i);
                $price = $random->range($priceMin, $priceMax);
                $fixedValues = $this->pickFixed($fixed, $random);

                if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_PRODUCT, $sku) !== null) {
                    continue;
                }

                $product = $this->productFactory->create();
                $product->setSku($sku)
                    ->setName($name)
                    ->setData('url_key', $sku)
                    ->setAttributeSetId($attributeSetId)
                    ->setTypeId('simple')
                    ->setPrice($price)
                    ->setStatus(Status::STATUS_ENABLED)
                    ->setVisibility(Visibility::VISIBILITY_BOTH)
                    ->setWebsiteIds($websiteIds)
                    ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);

                foreach ($fixedValues as $code => $optionId) {
                    $product->setData($code, $optionId);
                }

                if ($tag !== '') {
                    $this->attachImages($product, $tag, $sku, true);
                }

                $productId = (int) $this->productRepository->save($product)->getId();
                $this->categoryLinkManagement->assignProductToCategories($sku, [(int) $categoryId]);
                $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_PRODUCT, (string) $productId, $sku);
                $created++;
            }
        }

        $output->writeln(sprintf('  <info>%d products created.</info>', $created));
    }

    /**
     * @param string[] $pool
     * @param string[] $suffixes
     * @param string[] $adjectives
     * @param string[] $nouns
     */
    private function composeSimpleName(
        array $pool,
        array $suffixes,
        array $adjectives,
        array $nouns,
        int $index,
        SeededRandom $random
    ): string {
        if ($pool !== []) {
            $name = $random->pick($pool);
            if ($suffixes !== []) {
                $name .= ' ' . $random->pick($suffixes);
            }
            return $name;
        }

        return $random->pick($adjectives) . ' ' . $random->pick($nouns) . ' ' . $index;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Every website the catalog belongs on: all of the run's websites for a topology profile,
     * the single profile website otherwise, the current store's website with no store section.
     *
     * @return int[]
     */
    private function targetWebsiteIds(RunContext $context): array
    {
        $store = $context->getStore();
        if ($store !== null) {
            return $store->allWebsiteIds();
        }

        return [(int) $this->storeManager->getStore()->getWebsiteId()];
    }

    /**
     * @param array<string, array<int, string>> $requested code => [labels]
     * @return array<string, array<int, string>> code => [optionId => label] (only options that exist)
     */
    private function resolveAxes(array $requested, OutputInterface $output): array
    {
        $axes = [];
        foreach ($requested as $code => $labels) {
            $available = $this->optionLabelMap((string) $code); // label => optionId
            $selected = [];
            foreach ((array) $labels as $label) {
                if (isset($available[$label])) {
                    $selected[(int) $available[$label]] = (string) $label;
                } else {
                    $output->writeln(sprintf('  <comment>Axis %s: option "%s" not found; skipped.</comment>', $code, $label));
                }
            }
            if ($selected !== []) {
                $axes[(string) $code] = $selected;
            }
        }

        return $axes;
    }

    /**
     * @param array<string, array<int, string>> $requested code => [labels]
     * @return array<string, array<int, string>> code => [optionId => label]
     */
    private function resolveFixedAttributes(array $requested): array
    {
        $fixed = [];
        foreach ($requested as $code => $labels) {
            $available = $this->optionLabelMap((string) $code);
            $selected = [];
            foreach ((array) $labels as $label) {
                if (isset($available[$label])) {
                    $selected[(int) $available[$label]] = (string) $label;
                }
            }
            if ($selected !== []) {
                $fixed[(string) $code] = $selected;
            }
        }

        return $fixed;
    }

    /**
     * @param array<string, array<int, string>> $fixed
     * @return array<string, int> code => chosen optionId
     */
    private function pickFixed(array $fixed, \Siteation\Seed\Model\Random\SeededRandom $random): array
    {
        $chosen = [];
        foreach ($fixed as $code => $optionMap) {
            $ids = array_keys($optionMap);
            $chosen[$code] = (int) $ids[$random->range(0, count($ids) - 1)];
        }

        return $chosen;
    }

    /** @return array<string, int> label => optionId (excludes the empty option) */
    private function optionLabelMap(string $code): array
    {
        $map = [];
        $attribute = $this->attributeRepository->get($code);
        foreach ($attribute->getOptions() ?? [] as $option) {
            if ((string) $option->getValue() !== '') {
                $map[(string) $option->getLabel()] = (int) $option->getValue();
            }
        }

        return $map;
    }

    /**
     * Cartesian product of axis option ids.
     *
     * @param array<string, array<int, string>> $axes code => [optionId => label]
     * @return array<int, array<string, int>> list of [code => optionId]
     */
    private function cartesian(array $axes): array
    {
        $result = [[]];
        foreach ($axes as $code => $optionMap) {
            $next = [];
            foreach ($result as $combo) {
                foreach (array_keys($optionMap) as $optionId) {
                    $next[] = $combo + [$code => (int) $optionId];
                }
            }
            $result = $next;
        }

        return $result;
    }

    private function resolveAttributeSetId(string $name): int
    {
        $default = (int) $this->eavConfig->getEntityType(Product::ENTITY)->getDefaultAttributeSetId();
        if ($name === '') {
            return $default;
        }

        $criteria = $this->searchCriteriaBuilder->addFilter('attribute_set_name', $name)->create();
        $items = $this->attributeSetRepository->getList($criteria)->getItems();
        $set = $items ? reset($items) : null;

        return $set !== null ? (int) $set->getId() : $default;
    }

    /**
     * Attach a deterministic base image (and optionally a small gallery) from the tag's pool.
     * $product is the catalog Product model (addImageToMediaGallery is a model method).
     */
    private function attachImages(Product $product, string $tag, string $key, bool $withGallery): void
    {
        $base = $this->imageAssigner->pick($tag, $key);
        if ($base === null || !is_file($base)) {
            return;
        }

        $product->addImageToMediaGallery($base, ['image', 'small_image', 'thumbnail'], false, false);

        if ($withGallery) {
            foreach ($this->imageAssigner->pickMany($tag, $key . ':gallery', 3) as $extra) {
                if ($extra !== $base && is_file($extra)) {
                    $product->addImageToMediaGallery($extra, null, false, false);
                }
            }
        }
    }

    private function slug(string $value): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $value), '-'));

        return $slug !== '' ? $slug : 'x';
    }

    private function shortDescription(string $name, \Siteation\Seed\Model\Random\SeededRandom $random): string
    {
        $hooks = [
            'Built for everyday comfort and effortless style.',
            'Lightweight construction that keeps you moving.',
            'A wardrobe staple, reworked for the modern day.',
            'Designed to go the distance without slowing down.',
            'Clean lines, durable materials, all-day wearability.',
        ];

        return sprintf('<p>%s %s</p>', $name . '.', $random->pick($hooks));
    }

    private function description(string $name, \Siteation\Seed\Model\Random\SeededRandom $random): string
    {
        $bodies = [
            'Crafted from premium materials with attention to every seam, this piece balances comfort and longevity.',
            'A considered silhouette meets hard-wearing construction, ready for whatever the day brings.',
            'Engineered for support where you need it and flexibility where you want it.',
        ];

        return sprintf('<p><strong>%s</strong></p><p>%s</p>', $name, $random->pick($bodies));
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<string, string> natural-key path => url_key for leaf categories only
     */
    private function leafCategories(array $nodes, string $parentPath = ''): array
    {
        $leaves = [];
        foreach ($nodes as $node) {
            $urlKey = (string) ($node['url_key'] ?? '');
            $path = $parentPath . '/' . $urlKey;
            if (is_array($node['children'] ?? null) && $node['children'] !== []) {
                $leaves += $this->leafCategories($node['children'], $path);
            } else {
                $leaves[$path] = $urlKey;
            }
        }

        return $leaves;
    }
}

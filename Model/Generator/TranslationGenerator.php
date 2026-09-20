<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes per-store-view catalog content from the profile's translations.json, so a nl_NL view shows
 * Dutch product and category names, not just Dutch chrome. Word-map based: generated names are
 * composed from the profile's vocabulary, so translating the vocabulary translates every name, and
 * the mapping stays deterministic. Store-scoped attribute rows die with their product, category or
 * store view (FK cascade), so nothing here needs tracking.
 *
 * translations.json:
 *   {
 *     "catalog_words":  { "nl_NL": { "Nordic": "Noords", "Lamp": "Lamp", ... }, ... },
 *     "categories":     { "nl_NL": { "Living": "Wonen", ... }, ... },
 *     "descriptions":   { "nl_NL": { "short": "<p>%name%. ...</p>", "long": "..." }, ... }
 *   }
 */
class TranslationGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductAction $productAction,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryFactory $categoryFactory,
        private readonly CategoryResource $categoryResource,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'translations';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) $context->profile->get('translations', []);
        $store = $context->getStore();
        if ($config === [] || $store === null || count($store->viewLocales) < 1) {
            $output->writeln('  <comment>No translations config or no store views; skipping.</comment>');
            return;
        }

        $words = (array) ($config['catalog_words'] ?? []);
        $categoryNames = (array) ($config['categories'] ?? []);
        $descriptions = (array) ($config['descriptions'] ?? []);

        $translatedProducts = 0;
        $translatedCategories = 0;

        foreach ($store->viewLocales as $viewId => $locale) {
            $wordMap = (array) ($words[$locale] ?? []);
            $descTemplates = (array) ($descriptions[$locale] ?? []);
            if ($wordMap !== []) {
                $translatedProducts += $this->translateProducts($context, (int) $viewId, $wordMap, $descTemplates);
            }

            $categoryMap = (array) ($categoryNames[$locale] ?? []);
            if ($categoryMap !== []) {
                $translatedCategories += $this->translateCategories($context, (int) $viewId, $categoryMap);
            }
        }

        $output->writeln(sprintf(
            '  <info>%d product and %d category store-view values written.</info>',
            $translatedProducts,
            $translatedCategories
        ));
    }

    /** @param array<string, string> $wordMap */
    private function translateProducts(RunContext $context, int $viewId, array $wordMap, array $descTemplates): int
    {
        $written = 0;
        foreach ($this->tracker->entriesOfType($context->profile->getCode(), EntityTracker::TYPE_PRODUCT) as $entry) {
            try {
                $product = $this->productRepository->get($entry['natural_key']);
            } catch (\Throwable) {
                continue;
            }

            $translated = $this->applyWordMap((string) $product->getName(), $wordMap);
            $values = ['name' => $translated];
            if (($descTemplates['short'] ?? '') !== '') {
                $values['short_description'] = str_replace('%name%', $translated, (string) $descTemplates['short']);
            }
            if (($descTemplates['long'] ?? '') !== '') {
                $values['description'] = str_replace('%name%', $translated, (string) $descTemplates['long']);
            }

            $this->productAction->updateAttributes([(int) $product->getId()], $values, $viewId);
            $written++;
        }

        return $written;
    }

    /** @param array<string, string> $categoryMap keyed by the category's default-scope name */
    private function translateCategories(RunContext $context, int $viewId, array $categoryMap): int
    {
        $written = 0;
        $profileCode = $context->profile->getCode();
        $tracked = array_merge(
            $this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_ROOT_CATEGORY),
            $this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_CATEGORY)
        );

        foreach ($tracked as $entry) {
            try {
                $default = $this->categoryRepository->get((int) $entry['entity_id']);
            } catch (\Throwable) {
                continue;
            }

            $translated = $categoryMap[(string) $default->getName()] ?? null;
            if ($translated === null) {
                continue;
            }

            // saveAttribute honours the model's store id; the repository save does not and lands
            // the value on the default store view instead.
            $scoped = $this->categoryFactory->create();
            $scoped->setStoreId($viewId);
            $this->categoryResource->load($scoped, (int) $entry['entity_id']);
            if (!$scoped->getId()) {
                continue;
            }
            $scoped->setName($translated);
            $this->categoryResource->saveAttribute($scoped, 'name');
            $written++;
        }

        return $written;
    }

    /** @param array<string, string> $wordMap */
    private function applyWordMap(string $name, array $wordMap): string
    {
        $parts = explode(' ', $name);
        foreach ($parts as $i => $part) {
            if (isset($wordMap[$part])) {
                $parts[$i] = $wordMap[$part];
            }
        }

        return implode(' ', $parts);
    }
}

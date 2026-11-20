<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Siteation\Seed\Model\Catalog\CategoryUpdatePlan;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Siteation\Seed\Model\Translation\StoreValues;
use Siteation\Seed\Model\Translation\TranslationSnapshot;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes the full per view text of declared products, categories and attribute labels from the
 * profile's i18n/<locale>.json files, at every store view of that locale.
 *
 * i18n/nl_NL.json:
 *   {
 *     "products":   { "<sku>": { "name", "short_description", "description", "meta_title", "meta_description" } },
 *     "categories": { "<url_key or parent/child path>": { "name", "description", "meta_title", "meta_description" } },
 *     "attributes": { "<code>": { "label": "<filter label>", "options": { "<admin label>": "<label>" } } }
 *   }
 *
 * A field left out keeps the default value. `url_key` is only written when profile.json sets
 * `translate_url_keys`. A value is rewritten only while the view still holds what the seed last wrote
 * there (or nothing), so merchant edits survive a re-run. Product and category rows die with their
 * entity; option and attribute labels are tracked so `seed:clean` removes the ones the seed created.
 */
class ViewTranslationGenerator implements GeneratorInterface
{
    public const PRODUCT_FIELDS = ['name', 'short_description', 'description', 'meta_title', 'meta_description'];
    public const CATEGORY_FIELDS = ['name', 'description', 'meta_title', 'meta_description'];

    /** @var array<string, array<string, string>> */
    private array $snapshot = [];
    /** @var array<string, array<string, string>> */
    private array $next = [];
    private int $changes = 0;

    public function __construct(
        private readonly StoreValues $storeValues,
        private readonly TranslationSnapshot $translationSnapshot,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'view translations';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $files = (array) $context->profile->get('i18n', []);
        $store = $context->getStore();
        if ($files === [] || $store === null) {
            $output->writeln('  <comment>No i18n files or no store section; skipping.</comment>');
            return;
        }

        $code = $context->profile->getCode();
        $this->snapshot = $this->translationSnapshot->get($code);
        $this->next = [];
        $this->changes = 0;
        $urlKeys = (bool) $context->profile->get('translate_url_keys', false);
        $productFields = $urlKeys ? [...self::PRODUCT_FIELDS, 'url_key'] : self::PRODUCT_FIELDS;
        $categoryFields = $urlKeys ? [...self::CATEGORY_FIELDS, 'url_key'] : self::CATEGORY_FIELDS;

        $skus = [];
        foreach ($files as $file) {
            $skus = [...$skus, ...array_map('strval', array_keys((array) ($file['products'] ?? [])))];
        }
        $productIds = $this->storeValues->productIds(array_values(array_unique($skus)));
        $categoryIds = $this->categoryIds($code);

        foreach ($store->viewLocales as $viewId => $locale) {
            $file = (array) ($files[$locale] ?? []);
            foreach ((array) ($file['products'] ?? []) as $sku => $fields) {
                if (isset($productIds[(string) $sku])) {
                    $id = $productIds[(string) $sku];
                    $this->apply('product', $id, (int) $viewId, $this->pick((array) $fields, $productFields));
                }
            }
            foreach ((array) ($file['categories'] ?? []) as $key => $fields) {
                $id = self::resolveCategory((string) $key, $categoryIds);
                if ($id !== null) {
                    $this->apply('category', $id, (int) $viewId, $this->pick((array) $fields, $categoryFields));
                }
            }
            foreach ((array) ($file['attributes'] ?? []) as $attributeCode => $labels) {
                $this->applyAttribute($context, (string) $attributeCode, (array) $labels, (int) $viewId);
            }
        }

        $this->translationSnapshot->save($code, $this->next);
        $output->writeln(sprintf('  <info>%d store view value(s) written.</info>', $this->changes));
    }

    /**
     * The category id a translation key names: a full url_key path, or a url_key only one category has.
     *
     * @param string $key
     * @param array<string, int> $categoryIds natural key ("/parent/child") => category id
     * @return int|null
     */
    public static function resolveCategory(string $key, array $categoryIds): ?int
    {
        $path = '/' . trim($key, '/');
        if (isset($categoryIds[$path])) {
            return $categoryIds[$path];
        }
        if (str_contains(trim($key, '/'), '/')) {
            return null;
        }
        $matches = array_filter(
            $categoryIds,
            static fn (string $naturalKey): bool => str_ends_with($naturalKey, $path),
            ARRAY_FILTER_USE_KEY
        );

        return count($matches) === 1 ? (int) reset($matches) : null;
    }

    /** @return array<string, int> natural key => category id */
    private function categoryIds(string $profileCode): array
    {
        $ids = [];
        foreach ($this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_CATEGORY) as $entry) {
            $ids[(string) $entry['natural_key']] = (int) $entry['entity_id'];
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $fields
     * @param string[] $allowed
     * @return array<string, string> the non empty allowed fields
     */
    private function pick(array $fields, array $allowed): array
    {
        $picked = [];
        foreach ($allowed as $field) {
            $value = $fields[$field] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                $picked[$field] = (string) $value;
            }
        }

        return $picked;
    }

    /**
     * @param string $entity "product" or "category"
     * @param int $entityId
     * @param int $viewId
     * @param array<string, string> $shipped
     */
    private function apply(string $entity, int $entityId, int $viewId, array $shipped): void
    {
        if ($shipped === []) {
            return;
        }
        $key = sprintf('%s:%d@%d', $entity, $entityId, $viewId);
        $current = $this->storeValues->read($entity, $entityId, $viewId, array_keys($shipped));
        $plan = CategoryUpdatePlan::plan($shipped, $current, $this->snapshot[$key] ?? []);
        if ($plan['writes'] !== []) {
            $this->storeValues->write($entity, $entityId, $viewId, $plan['writes']);
            $this->changes += count($plan['writes']);
        }
        $this->next[$key] = $plan['snapshot'];
    }

    /**
     * @param RunContext $context
     * @param string $attributeCode
     * @param array<string, mixed> $labels {label?, options?: {admin label: label}}
     * @param int $viewId
     */
    private function applyAttribute(RunContext $context, string $attributeCode, array $labels, int $viewId): void
    {
        $attributeId = $this->storeValues->attributeId($attributeCode);
        if ($attributeId === null) {
            return;
        }
        if (is_scalar($labels['label'] ?? null) && (string) $labels['label'] !== '') {
            $this->applyLabel($context, 'attribute', $attributeId, $viewId, (string) $labels['label'], $attributeCode);
        }
        $optionIds = $this->storeValues->optionIds($attributeId);
        foreach ((array) ($labels['options'] ?? []) as $adminLabel => $label) {
            if (isset($optionIds[(string) $adminLabel]) && is_scalar($label) && (string) $label !== '') {
                $this->applyLabel(
                    $context,
                    'option',
                    $optionIds[(string) $adminLabel],
                    $viewId,
                    (string) $label,
                    $attributeCode . '/' . $adminLabel
                );
            }
        }
    }

    private function applyLabel(
        RunContext $context,
        string $kind,
        int $ownerId,
        int $viewId,
        string $value,
        string $naturalKey
    ): void {
        $key = sprintf('%s:%d@%d', $kind, $ownerId, $viewId);
        $existing = $this->storeValues->readLabel($kind, $ownerId, $viewId);
        $current = $existing !== null && $existing['value'] !== '' ? ['label' => $existing['value']] : [];
        $plan = CategoryUpdatePlan::plan(['label' => $value], $current, $this->snapshot[$key] ?? []);
        if ($plan['writes'] !== []) {
            $labelId = $this->storeValues->writeLabel($kind, $ownerId, $viewId, $value);
            $this->changes++;
            if ($existing === null) {
                $this->tracker->record(
                    $context->runId,
                    $context->profile->getCode(),
                    $kind === 'option' ? EntityTracker::TYPE_OPTION_STORE_LABEL : EntityTracker::TYPE_ATTRIBUTE_STORE_LABEL,
                    (string) $labelId,
                    $naturalKey . '@' . $viewId
                );
            }
        }
        $this->next[$key] = $plan['snapshot'];
    }
}

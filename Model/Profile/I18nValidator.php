<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Profile;

use Siteation\Seed\Model\Generator\ViewTranslationGenerator;

/**
 * Checks the profile's i18n/<locale>.json files and the translations on cms.json entries: every key
 * names something the profile declares, every locale belongs to a declared view, and translated text
 * keeps the source's HTML tags, `%` placeholders and `{{...}}` directives, so a broken translation run
 * fails here instead of on the storefront.
 */
class I18nValidator
{
    /**
     * @param Profile $profile
     * @return string[] errors, empty when valid
     */
    public function validate(Profile $profile): array
    {
        $errors = [];
        $store = (array) $profile->get('store', []);
        $locales = self::viewLocales($store);
        $files = (array) $profile->get('i18n', []);

        if ($files !== [] && $store === []) {
            $errors[] = 'i18n files need a store section: they write at the profile\'s own store views.';
        }

        $products = $files !== [] ? $this->declaredProducts($profile) : null;
        $categories = $this->categoryPaths($profile->getCategories());
        $attributes = $this->attributeOptions($profile);
        $productFields = [...ViewTranslationGenerator::PRODUCT_FIELDS, 'url_key'];
        $categoryFields = [...ViewTranslationGenerator::CATEGORY_FIELDS, 'url_key'];

        foreach ($files as $locale => $file) {
            $where = sprintf('i18n/%s.json', $locale);
            if (!in_array((string) $locale, $locales, true)) {
                $errors[] = sprintf(
                    '%s: locale "%s" is not the locale of a declared store view (%s).',
                    $where,
                    $locale,
                    $locales === [] ? 'none declared' : implode(', ', $locales)
                );
            }
            if (!is_array($file)) {
                continue;
            }
            foreach ((array) ($file['products'] ?? []) as $sku => $fields) {
                $sku = (string) $sku;
                if ($products === null) {
                    $errors[] = sprintf('%s: product "%s" needs declared products (products.json mode "declared").', $where, $sku);
                    continue;
                }
                if (!isset($products[$sku])) {
                    $errors[] = sprintf('%s: product "%s" is not a SKU in the declared products file.', $where, $sku);
                    continue;
                }
                $this->checkFields("$where products.$sku", (array) $fields, $products[$sku], $productFields, $errors);
            }
            foreach ((array) ($file['categories'] ?? []) as $key => $fields) {
                $path = $this->categoryKey((string) $key, $categories, "$where categories", $errors);
                if ($path !== null) {
                    $this->checkFields("$where categories.$key", (array) $fields, $categories[$path], $categoryFields, $errors);
                }
            }
            foreach ((array) ($file['attributes'] ?? []) as $code => $labels) {
                $code = (string) $code;
                if (!isset($attributes[$code])) {
                    $errors[] = sprintf('%s: attribute "%s" is not declared in attributes.json.', $where, $code);
                    continue;
                }
                foreach (array_keys((array) (((array) $labels)['options'] ?? [])) as $option) {
                    if (!in_array((string) $option, $attributes[$code], true)) {
                        $errors[] = sprintf(
                            '%s: option "%s" is not an option of attribute "%s" in attributes.json.',
                            $where,
                            $option,
                            $code
                        );
                    }
                }
            }
        }

        $this->checkCms($profile, $errors);

        return $errors;
    }

    /**
     * Every locale a store view of the profile uses, from any `locale` in store.json.
     *
     * @param array<string, mixed> $store
     * @return string[]
     */
    public static function viewLocales(array $store): array
    {
        $locales = [];
        array_walk_recursive($store, static function (mixed $value, string|int $key) use (&$locales): void {
            if ($key === 'locale' && is_string($value) && $value !== '') {
                $locales[$value] = true;
            }
        });

        return array_keys($locales);
    }

    /**
     * Why translated text does not keep the source's markup, null when it does.
     *
     * @param string $source
     * @param string $translated
     * @return string|null
     */
    public static function markupDrift(string $source, string $translated): ?string
    {
        $tags = static function (string $html): array {
            preg_match_all('#<\s*(/?)\s*([a-z][a-z0-9-]*)#i', $html, $m, PREG_SET_ORDER);
            $names = array_map(static fn (array $t): string => $t[1] . strtolower($t[2]), $m);
            sort($names);
            return $names;
        };
        if ($tags($source) !== $tags($translated)) {
            return 'has different HTML tags than the source';
        }
        if (substr_count($source, '%') !== substr_count($translated, '%')) {
            return 'has a different number of % placeholders than the source';
        }
        $directives = static function (string $text): array {
            preg_match_all('/\{\{\s*([a-z]+)/i', $text, $m);
            $names = array_map('strtolower', $m[1]);
            sort($names);
            return $names;
        };
        if ($directives($source) !== $directives($translated)) {
            return 'has different {{...}} directives than the source';
        }

        return null;
    }

    /**
     * @param string $where
     * @param array<string, mixed> $fields
     * @param array<string, string> $source field => default value
     * @param string[] $allowed
     * @param string[] $errors
     */
    private function checkFields(string $where, array $fields, array $source, array $allowed, array &$errors): void
    {
        foreach ($fields as $field => $value) {
            if (!in_array((string) $field, $allowed, true)) {
                $errors[] = sprintf('%s: "%s" is not a translatable field (%s).', $where, $field, implode(', ', $allowed));
                continue;
            }
            if (!is_string($value)) {
                $errors[] = sprintf('%s.%s must be a string.', $where, $field);
                continue;
            }
            $drift = self::markupDrift((string) ($source[$field] ?? ''), $value);
            if ($drift !== null) {
                $errors[] = sprintf('%s.%s %s.', $where, $field, $drift);
            }
        }
    }

    /**
     * @param string $key bare url_key or parent/child path
     * @param array<string, array<string, string>> $categories
     * @param string $where
     * @param string[] $errors
     * @return string|null the category path the key names
     */
    private function categoryKey(string $key, array $categories, string $where, array &$errors): ?string
    {
        $path = '/' . trim($key, '/');
        if (isset($categories[$path])) {
            return $path;
        }
        $matches = str_contains(trim($key, '/'), '/') ? [] : array_values(array_filter(
            array_keys($categories),
            static fn (string $candidate): bool => str_ends_with($candidate, $path)
        ));
        if (count($matches) === 1) {
            return $matches[0];
        }
        $errors[] = $matches === []
            ? sprintf('%s: "%s" is not a category url_key or path in the profile.', $where, $key)
            : sprintf(
                '%s: url_key "%s" is used by more than one category; key it by its path (%s).',
                $where,
                $key,
                implode(', ', array_map(static fn (string $p): string => '"' . ltrim($p, '/') . '"', $matches))
            );

        return null;
    }

    /**
     * @param Profile $profile
     * @return array<string, array<string, string>>|null sku => source text fields, null without declared products
     */
    private function declaredProducts(Profile $profile): ?array
    {
        $products = $profile->getProducts();
        if (($products['mode'] ?? null) !== 'declared') {
            return null;
        }
        try {
            $file = $profile->resolveFile((string) ($products['file'] ?? 'products.csv'));
        } catch (\InvalidArgumentException) {
            return [];
        }
        $handle = is_file($file) ? fopen($file, 'rb') : false;
        if ($handle === false) {
            return [];
        }
        $header = fgetcsv($handle, null, ',', '"', '\\');
        $header = is_array($header) ? array_map('strval', $header) : [];
        $skus = [];
        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $values = array_combine($header, array_pad(array_slice($row, 0, count($header)), count($header), ''));
            $sku = trim((string) ($values['sku'] ?? ''));
            if ($sku === '' || isset($skus[$sku]) || (string) ($values['store_view_code'] ?? '') !== '') {
                continue;
            }
            $skus[$sku] = array_map('strval', array_intersect_key($values, array_flip(ViewTranslationGenerator::PRODUCT_FIELDS)));
        }
        fclose($handle);

        return $skus;
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     * @param string $prefix
     * @return array<string, array<string, string>> "/parent/child" => source text fields
     */
    private function categoryPaths(array $categories, string $prefix = ''): array
    {
        $paths = [];
        foreach ($categories as $category) {
            $path = $prefix . '/' . (string) ($category['url_key'] ?? '');
            $paths[$path] = array_map(
                'strval',
                array_filter(
                    array_intersect_key($category, array_flip(ViewTranslationGenerator::CATEGORY_FIELDS)),
                    'is_scalar'
                )
            );
            if (is_array($category['children'] ?? null)) {
                $paths += $this->categoryPaths($category['children'], $path);
            }
        }

        return $paths;
    }

    /**
     * @param Profile $profile
     * @return array<string, string[]> attribute code => admin option labels
     */
    private function attributeOptions(Profile $profile): array
    {
        $attributes = [];
        foreach ((array) ($profile->getAttributes()['definitions'] ?? []) as $definition) {
            $code = (string) (((array) $definition)['code'] ?? '');
            if ($code === '') {
                continue;
            }
            $attributes[$code] = array_map(
                static fn (mixed $option): string => is_array($option) ? (string) ($option['label'] ?? '') : (string) $option,
                array_values((array) (((array) $definition)['options'] ?? []))
            );
        }

        return $attributes;
    }

    /**
     * @param Profile $profile
     * @param string[] $errors
     */
    private function checkCms(Profile $profile, array &$errors): void
    {
        $cms = (array) $profile->get('cms', []);
        foreach (['pages', 'blocks'] as $kind) {
            foreach ((array) ($cms[$kind] ?? []) as $entry) {
                $entry = (array) $entry;
                $identifier = (string) ($entry['identifier'] ?? '?');
                foreach ((array) ($entry['translations'] ?? []) as $locale => $localized) {
                    $content = ((array) $localized)['content'] ?? null;
                    if (!is_string($content)) {
                        continue;
                    }
                    $drift = self::cmsDrift((string) ($entry['content'] ?? ''), $content);
                    if ($drift !== null) {
                        $errors[] = sprintf('cms.json %s "%s" translation %s %s.', $kind, $identifier, $locale, $drift);
                    }
                }
            }
        }
    }

    /**
     * CMS content only has to keep its widget directives and the number of `{{...}}`; its prose and
     * markup may be restructured per language.
     */
    private static function cmsDrift(string $source, string $translated): ?string
    {
        $widgets = static function (string $text): array {
            preg_match_all('/\{\{\s*widget\b[^}]*\}\}/i', $text, $m);
            $found = array_map(static fn (string $w): string => (string) preg_replace('/\s+/', ' ', $w), $m[0]);
            sort($found);
            return $found;
        };
        if ($widgets($source) !== $widgets($translated)) {
            return 'has different widget directives than the source';
        }
        if (substr_count($source, '{{') !== substr_count($translated, '{{')) {
            return 'has a different number of {{...}} directives than the source';
        }

        return null;
    }
}

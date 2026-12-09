<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Profile;

use Nebula\Seed\Model\Store\ViewOwnership;

/**
 * Validates a loaded profile and returns a list of human-readable error strings (empty = valid).
 * Covers structural essentials plus cross-reference checks that catch real authoring mistakes:
 * category-keyed maps must reference real leaf url-keys, the configured attribute set must be one
 * the profile defines, configurable axes must exist, and referenced image tags must be in the manifest.
 */
class ProfileValidator
{
    private const CATEGORY_BUILT_INS = [
        'name', 'url_key', 'children', 'include_in_menu', 'is_anchor', 'image', 'available_sort_by',
        'default_sort_by', 'description', 'short_description', 'meta_title', 'meta_description', 'display_mode',
    ];

    private const RESERVED_VIEW_CODES = ['admin', 'default'];

    /** @return string[] */
    public function validate(Profile $profile): array
    {
        $errors = [];

        if ($profile->getCode() === '') {
            $errors[] = 'Profile is missing a "code".';
        }

        if ($profile->getCategories() === []) {
            $errors[] = 'Profile defines no "categories".';
        }

        foreach ($this->flattenCategories($profile->getCategories()) as $path => $category) {
            if (!isset($category['name']) || (string) $category['name'] === '') {
                $errors[] = sprintf('Category at "%s" is missing a "name".', $path);
            }
            if (!isset($category['url_key']) || (string) $category['url_key'] === '') {
                $errors[] = sprintf('Category at "%s" is missing a "url_key".', $path);
            }
        }

        $this->validateCategoryAttributes($profile, $errors);

        $attributes = $profile->getAttributes();
        if (isset($attributes['set'], $attributes['sets'])) {
            $errors[] = 'attributes.json declares both "set" and "sets"; use one.';
        }
        if (isset($attributes['sets']) && !is_array($attributes['sets'])) {
            $errors[] = 'attributes.json "sets" must be a list of attribute sets.';
        }
        $setNames = [];
        foreach ($profile->getAttributeSets() as $set) {
            $name = (string) ($set['name'] ?? '');
            if ($name === '') {
                $errors[] = 'An attribute set in attributes.json has no "name".';
            } elseif (in_array($name, $setNames, true)) {
                $errors[] = sprintf('Attribute set "%s" is declared twice in attributes.json.', $name);
            }
            $setNames[] = $name;
            $this->validateSetGroups($name, $set, $errors);
        }

        $leafKeys = $this->leafUrlKeys($profile->getCategories());
        $products = $profile->getProducts();

        if ($products !== []) {
            $this->validateProducts($profile, $products, $leafKeys, $errors);
        }

        $store = (array) $profile->get('store', []);
        if (isset($store['websites'])) {
            $this->validateTopology($store, $errors);
        }
        if (isset($store['views'])) {
            $this->validateExtraViews($profile->getCode(), $store, $errors);
        }
        $this->validateViewBlocks($profile, $store, $errors);

        $media = $profile->get('media');
        if ($media !== null && (!is_array($media) || ($media['url'] ?? '') === ''
            || !preg_match('/^[0-9a-f]{64}$/i', (string) ($media['sha256'] ?? '')))
        ) {
            $errors[] = 'media.json needs a "url" and a 64 character hex "sha256".';
        }

        if ($profile->get('activation') !== null && $store === []) {
            $errors[] = 'activation needs a store section: it only writes at the profile\'s own store view.';
        }

        $perCustomer = ((array) $profile->get('orders', []))['per_customer'] ?? null;
        if ($perCustomer !== null) {
            $min = is_array($perCustomer) ? ($perCustomer['min'] ?? null) : null;
            $max = is_array($perCustomer) ? ($perCustomer['max'] ?? null) : null;
            if (!is_int($min) || !is_int($max) || $min < 0 || $min > $max) {
                $errors[] = 'orders.json "per_customer" needs integer "min" and "max", 0 <= min <= max.';
            }
        }

        $menu = $profile->get('menu');
        if ($menu !== null && $store === []) {
            $errors[] = 'menu needs a store section: it only links the menu to the profile\'s own store view.';
        }
        if ($menu !== null && !is_array($menu['items'] ?? null)) {
            $errors[] = 'menu.json needs an "items" list of menu nodes.';
        }

        return [...$errors, ...(new I18nValidator())->validate($profile)];
    }

    /**
     * Extra views of a default view profile: `views: [{code, name?, locale, sort_order?}]`.
     *
     * @param string $profileCode
     * @param array<string, mixed> $store
     * @param string[] $errors
     */
    private function validateExtraViews(string $profileCode, array $store, array &$errors): void
    {
        if (($store['default'] ?? false) !== true) {
            $errors[] = 'store.views needs "default": true; a topology lists its views under each group.';
            return;
        }
        $views = $store['views'];
        if (!is_array($views) || $views === [] || !array_is_list($views)) {
            $errors[] = 'store.views must be a non-empty list of views.';
            return;
        }

        $codes = [];
        foreach ($views as $i => $view) {
            $view = (array) $view;
            $where = sprintf('store.views[%d]', $i);
            $code = (string) ($view['code'] ?? '');
            if (!preg_match('/^[a-z][a-z0-9_]*$/', $code)) {
                $errors[] = sprintf('%s needs a "code" of lowercase letters, digits and underscores, starting with a letter.', $where);
            } elseif (in_array($code, self::RESERVED_VIEW_CODES, true)) {
                $errors[] = sprintf('%s code "%s" is reserved by Magento.', $where, $code);
            } elseif ($code === $profileCode) {
                $errors[] = sprintf('%s code "%s" is the profile code, which already names the profile\'s own view.', $where, $code);
            } elseif (in_array($code, $codes, true)) {
                $errors[] = sprintf('%s code "%s" is used more than once.', $where, $code);
            }
            $codes[] = $code;

            if (!preg_match('/^[a-z]{2}_[A-Z]{2}$/', (string) ($view['locale'] ?? ''))) {
                $errors[] = sprintf('%s needs a "locale" in ll_CC form.', $where);
            }
            if (isset($view['sort_order']) && !is_int($view['sort_order'])) {
                $errors[] = sprintf('%s "sort_order" must be an integer.', $where);
            }
            foreach (array_diff(array_keys($view), ['code', 'name', 'locale', 'sort_order']) as $key) {
                $errors[] = sprintf(
                    '%s has unknown key "%s"; theme, skin and config belong in the views block of activation.json or config.json.',
                    $where,
                    $key
                );
            }
        }
    }

    /**
     * The `views.<code>` blocks of activation.json and config.json may only name declared extra views.
     *
     * @param Profile $profile
     * @param array<string, mixed> $store
     * @param string[] $errors
     */
    private function validateViewBlocks(Profile $profile, array $store, array &$errors): void
    {
        $declared = ViewOwnership::declaredCodes($store);
        foreach (['activation', 'config'] as $file) {
            $blocks = ((array) $profile->get($file, []))['views'] ?? null;
            if ($blocks === null) {
                continue;
            }
            if (!is_array($blocks) || ($blocks !== [] && array_is_list($blocks))) {
                $errors[] = sprintf('%s.json "views" must be an object keyed by store view code.', $file);
                continue;
            }
            foreach ($blocks as $code => $block) {
                $where = sprintf('%s.json views.%s', $file, $code);
                if (!in_array((string) $code, $declared, true)) {
                    $errors[] = sprintf('%s names no view declared in store.json "views".', $where);
                }
                if (!is_array($block)) {
                    $errors[] = sprintf('%s must be an object.', $where);
                    continue;
                }
                if ($file === 'activation') {
                    $this->validateActivationViewBlock($where, $block, $errors);
                }
            }
        }
    }

    /**
     * @param string $where
     * @param array<string, mixed> $block
     * @param string[] $errors
     */
    private function validateActivationViewBlock(string $where, array $block, array &$errors): void
    {
        if (array_key_exists('skin', $block) && (!is_string($block['skin']) || trim($block['skin']) === '')) {
            $errors[] = sprintf('%s "skin" must be a non-empty skin key.', $where);
        }
        if (array_key_exists('theme', $block) && (!is_string($block['theme']) || $block['theme'] === '')) {
            $errors[] = sprintf('%s "theme" must be a theme path such as Nebula/Storefront.', $where);
        }
        foreach (['config', 'previous'] as $key) {
            if (array_key_exists($key, $block) && !is_array($block[$key])) {
                $errors[] = sprintf('%s "%s" must be an object of config paths.', $where, $key);
            }
        }
        foreach (array_diff(array_keys($block), ['theme', 'skin', 'config', 'previous']) as $key) {
            $errors[] = sprintf('%s has unknown key "%s".', $where, $key);
        }
    }

    /**
     * @param array<string, mixed> $store
     * @param string[] $errors
     */
    private function validateTopology(array $store, array &$errors): void
    {
        $websites = $store['websites'];
        if (!is_array($websites) || $websites === []) {
            $errors[] = 'store.websites must be a non-empty list.';
            return;
        }

        $codes = [];
        $viewCodes = [];
        foreach ($websites as $i => $website) {
            $website = (array) $website;
            $where = sprintf('store.websites[%d]', $i);
            foreach (['code', 'name'] as $field) {
                if ((string) ($website[$field] ?? '') === '') {
                    $errors[] = sprintf('%s is missing "%s".', $where, $field);
                }
            }
            $codes[] = (string) ($website['code'] ?? '');

            $groups = (array) ($website['groups'] ?? []);
            if ($groups === []) {
                $errors[] = sprintf('%s defines no "groups".', $where);
            }
            foreach ($groups as $j => $group) {
                $group = (array) $group;
                $groupWhere = sprintf('%s.groups[%d]', $where, $j);
                foreach (['code', 'name'] as $field) {
                    if ((string) ($group[$field] ?? '') === '') {
                        $errors[] = sprintf('%s is missing "%s".', $groupWhere, $field);
                    }
                }
                $codes[] = (string) ($group['code'] ?? '');

                $views = (array) ($group['views'] ?? []);
                if ($views === []) {
                    $errors[] = sprintf('%s defines no "views".', $groupWhere);
                }
                foreach ($views as $k => $view) {
                    $view = (array) $view;
                    $viewWhere = sprintf('%s.views[%d]', $groupWhere, $k);
                    $viewCode = (string) ($view['code'] ?? '');
                    if ($viewCode === '') {
                        $errors[] = sprintf('%s is missing "code".', $viewWhere);
                    }
                    $codes[] = $viewCode;
                    $viewCodes[] = $viewCode;
                    $locale = (string) ($view['locale'] ?? '');
                    if ($locale !== '' && !preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale)) {
                        $errors[] = sprintf('%s locale "%s" is not a ll_CC locale code.', $viewWhere, $locale);
                    }
                }
            }
        }

        $duplicates = array_diff_assoc(array_filter($codes), array_unique(array_filter($codes)));
        foreach (array_unique($duplicates) as $duplicate) {
            $errors[] = sprintf('Topology code "%s" is used more than once; every code must be unique.', $duplicate);
        }

        $primary = (string) ($store['primary_view'] ?? '');
        if ($primary !== '' && !in_array($primary, $viewCodes, true)) {
            $errors[] = sprintf('store.primary_view "%s" does not match any view code.', $primary);
        }
    }

    /**
     * @param array<string, mixed> $products
     * @param string[] $errors
     */
    private function validateDeclaredProducts(Profile $profile, array $products, array &$errors): void
    {
        try {
            $file = $profile->resolveFile((string) ($products['file'] ?? 'products.csv'));
        } catch (\InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
            return;
        }

        if (!is_file($file)) {
            $errors[] = sprintf('Declared products file "%s" does not exist.', $file);
        }
        if ((array) $profile->get('store', []) === []) {
            $errors[] = 'Declared products need a store section: their categories must sit under the profile\'s own root.';
        }
    }

    /**
     * @param array<string, mixed> $products
     * @param array<int, string> $leafKeys
     * @param string[] $errors
     */
    private function validateBulkProducts(Profile $profile, array $products, array $leafKeys, array &$errors): void
    {
        if ((array) $profile->get('store', []) === []) {
            $errors[] = 'Bulk products need a store section: their categories must sit under the profile\'s own root.';
        }
        if ((int) ($products['count'] ?? 0) < 1) {
            $errors[] = 'Bulk products need a "count" of at least 1.';
        }
        if ($leafKeys === []) {
            $errors[] = 'Bulk products need at least one category.';
        }

        $declared = [];
        foreach ((array) ($profile->getAttributes()['definitions'] ?? []) as $definition) {
            if (!empty($definition['options'])) {
                $declared[(string) ($definition['code'] ?? '')] = true;
            }
        }
        foreach (['select_attributes', 'multiselect_attributes'] as $key) {
            foreach ((array) ($products[$key] ?? []) as $code) {
                if (!isset($declared[(string) $code])) {
                    $errors[] = sprintf('products.%s lists "%s", which attributes.json does not define with options.', $key, $code);
                }
            }
        }

        $this->validateCategoryScale($profile, $products, $errors);

        $anchor = (string) ($products['large_category']['url_key'] ?? '');
        if ($anchor !== '' && !in_array($anchor, $leafKeys, true)) {
            $errors[] = sprintf('products.large_category references "%s", which is not a leaf category url_key.', $anchor);
        }
    }

    /**
     * A category's "match" may only use the bulk mode's select and multiselect attributes, with declared options.
     *
     * @param array<string, mixed> $products
     * @param string[] $errors
     */
    private function validateCategoryScale(Profile $profile, array $products, array &$errors): void
    {
        $options = [];
        foreach ((array) ($profile->getAttributes()['definitions'] ?? []) as $definition) {
            $options[(string) ($definition['code'] ?? '')] = array_map(
                static fn (mixed $option): string => is_array($option) ? (string) ($option['label'] ?? '') : (string) $option,
                (array) ($definition['options'] ?? [])
            );
        }
        $usable = array_merge((array) ($products['select_attributes'] ?? []), (array) ($products['multiselect_attributes'] ?? []));

        foreach ($this->flattenCategories($profile->getCategories()) as $path => $category) {
            foreach ((array) ($category['match'] ?? []) as $code => $label) {
                if (!in_array((string) $code, $usable, true)) {
                    $errors[] = sprintf('Category %s matches on "%s", which is not a select or multiselect attribute of the bulk products.', $path, $code);
                } elseif (!in_array((string) $label, $options[(string) $code] ?? [], true)) {
                    $errors[] = sprintf('Category %s matches "%s" on "%s", which is not a declared option.', $path, $label, $code);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $products
     * @param array<int, string> $leafKeys
     * @param string[] $errors
     */
    private function validateProducts(Profile $profile, array $products, array $leafKeys, array &$errors): void
    {
        if (($products['mode'] ?? null) === 'declared') {
            $this->validateDeclaredProducts($profile, $products, $errors);
            return;
        }
        if (($products['mode'] ?? null) === 'bulk') {
            $this->validateBulkProducts($profile, $products, $leafKeys, $errors);
            return;
        }

        if (!isset($products['per_category'])) {
            $errors[] = 'Product config is present but missing "per_category".';
        }

        $setReferenced = (string) ($products['attribute_set'] ?? '');
        $setsDefined = array_map(
            static fn (array $set): string => (string) ($set['name'] ?? ''),
            $profile->getAttributeSets()
        );
        if ($setReferenced !== '' && $setsDefined !== [] && !in_array($setReferenced, $setsDefined, true)) {
            $errors[] = sprintf(
                'products.attribute_set "%s" does not match an attribute set defined in attributes.json ("%s").',
                $setReferenced,
                implode('", "', $setsDefined)
            );
        }

        // Configurable mode needs axes.
        if ((string) ($products['mode'] ?? 'simple') === 'configurable' && ($products['axes'] ?? []) === []) {
            $errors[] = 'Configurable products require non-empty "axes".';
        }

        // Category-keyed maps must reference real leaf categories.
        foreach (['image_tag_by_category', 'name_pool_by_category'] as $mapKey) {
            foreach (array_keys((array) ($products[$mapKey] ?? [])) as $urlKey) {
                if (!in_array($urlKey, $leafKeys, true)) {
                    $errors[] = sprintf('%s references "%s", which is not a leaf category url_key.', $mapKey, $urlKey);
                }
            }
        }

        // Referenced image tags should exist in the image manifest (else they silently fall back to
        // placeholder). Only checked when a manifest is present.
        $manifestTags = array_keys((array) ($profile->get('images', [])['tags'] ?? []));
        if ($manifestTags !== []) {
            $referenced = array_values((array) ($products['image_tag_by_category'] ?? []));
            if (($default = (string) ($products['image_tag'] ?? '')) !== '') {
                $referenced[] = $default;
            }
            foreach (array_unique($referenced) as $tag) {
                if (!in_array($tag, $manifestTags, true)) {
                    $errors[] = sprintf('Image tag "%s" is referenced but not declared in images.json.', $tag);
                }
            }
        }
    }

    /**
     * @param Profile $profile
     * @param string[] $errors
     */
    private function validateCategoryAttributes(Profile $profile, array &$errors): void
    {
        $declared = $profile->get('category_attributes');
        if ($declared === null) {
            return;
        }
        if (!is_array($declared)) {
            $errors[] = '"category_attributes" must be a list of attribute codes.';

            return;
        }

        $codes = [];
        foreach ($declared as $code) {
            if (!is_string($code) || preg_match('/^[a-z][a-z0-9_]*$/', $code) !== 1) {
                $errors[] = '"category_attributes" holds an entry that is not an attribute code.';
            } elseif (in_array($code, self::CATEGORY_BUILT_INS, true)) {
                $errors[] = sprintf('"category_attributes" lists "%s", which categories.json already sets itself.', $code);
            } else {
                $codes[] = $code;
            }
        }

        foreach ($this->flattenCategories($profile->getCategories()) as $path => $category) {
            foreach ($codes as $code) {
                if (isset($category[$code]) && !is_scalar($category[$code])) {
                    $errors[] = sprintf('Category at "%s" gives "%s" a value that is not a string, number or boolean.', $path, $code);
                }
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     * @return array<int, string> url_keys of leaf categories only
     */
    private function leafUrlKeys(array $categories): array
    {
        $leaves = [];
        foreach ($categories as $category) {
            $urlKey = (string) ($category['url_key'] ?? '');
            if (is_array($category['children'] ?? null) && $category['children'] !== []) {
                $leaves = array_merge($leaves, $this->leafUrlKeys($category['children']));
            } elseif ($urlKey !== '') {
                $leaves[] = $urlKey;
            }
        }

        return $leaves;
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     * @return array<string, array<string, mixed>> keyed by url_key path
     */
    private function flattenCategories(array $categories, string $prefix = ''): array
    {
        $flat = [];
        foreach ($categories as $category) {
            $key = $prefix . '/' . ($category['url_key'] ?? '?');
            $flat[$key] = $category;
            if (is_array($category['children'] ?? null)) {
                $flat += $this->flattenCategories($category['children'], $key);
            }
        }

        return $flat;
    }

    /**
     * Each named group once per set, each attribute in one place per set.
     *
     * @param array<string, mixed> $set
     * @param string[] $errors
     */
    private function validateSetGroups(string $setName, array $set, array &$errors): void
    {
        if (!isset($set['groups'])) {
            return;
        }
        if (!is_array($set['groups'])) {
            $errors[] = sprintf('Attribute set "%s": "groups" must be a list of groups.', $setName);
            return;
        }

        $placed = array_map('strval', is_array($set['attributes'] ?? null) ? $set['attributes'] : []);
        $groupNames = [];
        foreach ($set['groups'] as $group) {
            $groupName = is_array($group) ? (string) ($group['name'] ?? '') : '';
            if ($groupName === '') {
                $errors[] = sprintf('Attribute set "%s" has a group without a "name".', $setName);
                continue;
            }
            if (in_array(strtolower($groupName), $groupNames, true)) {
                $errors[] = sprintf('Attribute set "%s" declares group "%s" twice.', $setName, $groupName);
            }
            $groupNames[] = strtolower($groupName);
            foreach ((array) ($group['attributes'] ?? []) as $code) {
                if (in_array((string) $code, $placed, true)) {
                    $errors[] = sprintf(
                        'Attribute set "%s" places "%s" in more than one group.',
                        $setName,
                        (string) $code
                    );
                }
                $placed[] = (string) $code;
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;
use Magento\Framework\Serialize\Serializer\Json;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds the store's Nebula Menu Manager tree from menu.json, nodes addressed by natural key:
 *
 *   { "identifier": "main_menu", "title": "Beauty Navigation", "items": [
 *       { "type": "category", "title": "Skincare", "category": "skincare", "children": [...] },
 *       { "type": "cms_page", "title": "Journal", "page": "beauty-journal" },
 *       { "type": "static_block", "title": "Promo", "block": "skincare-promo" },
 *       { "type": "custom_url", "title": "Dry Skin", "url": "/skincare.html", "filter": { "skin_type": "Dry" } },
 *       { "type": "label", "title": "Shop by routine", "children": [...] } ] }
 *
 * A node may also carry `header_text`, `layout` (dropdown, mega or cards, top level only) and
 * `image`, a path inside the profile's media archive that is copied to pub/media/menu.
 *
 * Categories, pages and blocks must be ones this profile created. One menu per locale, so a
 * translated view links its own page and block variants. Writes straight to the Menu Manager
 * tables because that module ships with Nebula Pro and the seed must not depend on it.
 */
class MenuGenerator implements GeneratorInterface
{
    private const MENU_TABLE = 'siteation_nebula_menu';
    private const MENU_STORE_TABLE = 'siteation_nebula_menu_store';
    private const DEFAULT_IDENTIFIER = 'main_menu';
    private const IMAGE_DIR = 'menu';
    private const TYPES = ['category', 'cms_page', 'static_block', 'custom_url', 'label'];

    private int $nextId = 0;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker,
        private readonly EavConfig $eavConfig,
        private readonly Json $json,
        private readonly CacheInterface $cache,
        private readonly Filesystem $filesystem
    ) {
    }

    public function label(): string
    {
        return 'menu';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $menu = (array) $context->profile->get('menu', []);
        if ($menu === []) {
            $output->writeln('  <comment>No menu section; skipping.</comment>');
            return;
        }

        $store = $context->getStore();
        if ($store === null) {
            throw new \RuntimeException('menu needs the profile to create its own store view.');
        }

        $connection = $this->resource->getConnection();
        if (!$connection->isTableExists($this->resource->getTableName(self::MENU_TABLE))) {
            $output->writeln('  <comment>Nebula Menu Manager is not installed; skipping.</comment>');
            return;
        }

        $identifier = (string) ($menu['identifier'] ?? self::DEFAULT_IDENTIFIER);
        $title = (string) ($menu['title'] ?? $identifier);
        $items = (array) ($menu['items'] ?? []);

        $viewsByLocale = [];
        foreach ($store->viewLocales ?: [$store->storeViewId => ''] as $viewId => $locale) {
            $viewsByLocale[$locale][] = (int) $viewId;
        }

        foreach ($viewsByLocale as $locale => $viewIds) {
            $this->nextId = 0;
            $tree = $this->buildNodes($context, $items, (string) $locale);
            $menuId = $this->save($context, $identifier, $title, $tree, $viewIds, (string) $locale);
            $output->writeln(sprintf(
                '  %s (menu %d, %d nodes) for store view(s) %s',
                $identifier,
                $menuId,
                $this->nextId,
                implode(', ', $viewIds)
            ));
        }

        $this->cache->clean(['siteation_nebula_menu']);
    }

    /**
     * Resolves authored nodes into the shape the Menu Manager builder saves.
     *
     * @param RunContext $context
     * @param array<int, array<string, mixed>> $nodes
     * @param string $locale
     * @return array<int, array<string, mixed>>
     */
    private function buildNodes(RunContext $context, array $nodes, string $locale): array
    {
        $profileCode = $context->profile->getCode();
        $built = [];
        foreach ($nodes as $node) {
            $type = (string) ($node['type'] ?? '');
            if (!in_array($type, self::TYPES, true)) {
                throw new \RuntimeException(sprintf('Menu node "%s" has unknown type "%s".', $node['title'] ?? '', $type));
            }

            $extras = [];
            foreach (['header_text', 'layout'] as $field) {
                if ((string) ($node[$field] ?? '') !== '') {
                    $extras[$field] = (string) $node[$field];
                }
            }
            if ((string) ($node['image'] ?? '') !== '') {
                $extras['image'] = $this->copyImage($context, (string) $node['image']);
            }

            $built[] = $extras + [
                'id' => (string) ++$this->nextId,
                'type' => $type,
                'label' => (string) ($node['title'] ?? ''),
                'url' => $type === 'custom_url' ? $this->customUrl($node) : '',
                'page_id' => $type === 'cms_page'
                    ? $this->localizedId($profileCode, EntityTracker::TYPE_CMS_PAGE, (string) ($node['page'] ?? ''), $locale)
                    : '',
                'category_id' => $type === 'category'
                    ? $this->trackedId($profileCode, EntityTracker::TYPE_CATEGORY, '/' . trim((string) ($node['category'] ?? ''), '/'))
                    : '',
                'block_id' => $type === 'static_block'
                    ? $this->localizedId($profileCode, EntityTracker::TYPE_CMS_BLOCK, (string) ($node['block'] ?? ''), $locale)
                    : '',
                'filters' => [],
                'css_class' => (string) ($node['css_class'] ?? ''),
                'new_window' => (bool) ($node['new_window'] ?? false),
                'open' => false,
                'children' => $this->buildNodes($context, (array) ($node['children'] ?? []), $locale),
            ];
        }

        return $built;
    }

    /**
     * Copies a profile media image into pub/media/menu. A file already there is kept and left
     * untracked, so clean never removes an image the seed did not put there.
     *
     * @param RunContext $context
     * @param string $image path inside the profile's media archive
     * @return string root relative URL path, the form the Menu Manager accepts for an image
     */
    private function copyImage(RunContext $context, string $image): string
    {
        $image = trim($image, '/');
        if (in_array('..', explode('/', $image), true)) {
            throw new \InvalidArgumentException(sprintf('Menu image "%s" climbs out of the profile media.', $image));
        }

        $code = $context->profile->getCode();
        $mediaRoot = rtrim($this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->getAbsolutePath(), '/');
        $source = $mediaRoot . '/' . MediaGenerator::IMPORT_LINK_PREFIX . $code . '/' . $image;
        if (!is_file($source)) {
            throw new \RuntimeException(sprintf(
                'Menu image "%s" is not in the profile media (pub/media/%s%s).',
                $image,
                MediaGenerator::IMPORT_LINK_PREFIX,
                $code
            ));
        }

        $relative = self::IMAGE_DIR . '/' . basename($image);
        $target = $mediaRoot . '/' . $relative;
        if (!file_exists($target)) {
            $dir = dirname($target);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException(sprintf('Cannot create %s.', $dir));
            }
            if (!copy($source, $target)) {
                throw new \RuntimeException(sprintf('Cannot copy menu image to pub/media/%s.', $relative));
            }
            $this->tracker->record($context->runId, $code, EntityTracker::TYPE_CATEGORY_IMAGE, $relative, $relative);
        }

        return '/media/' . $relative;
    }

    /**
     * Appends the filter as option ids, the form the layered navigation reads from the query string.
     *
     * @param array<string, mixed> $node
     * @return string
     */
    private function customUrl(array $node): string
    {
        $url = (string) ($node['url'] ?? '');
        $query = [];
        foreach ((array) ($node['filter'] ?? []) as $code => $label) {
            $attribute = $this->eavConfig->getAttribute(Product::ENTITY, (string) $code);
            $optionId = $attribute->getId() ? $attribute->getSource()->getOptionId((string) $label) : null;
            if ($optionId === null || $optionId === '') {
                throw new \RuntimeException(sprintf('Menu filter %s = "%s" matches no attribute option.', $code, $label));
            }
            $query[(string) $code] = (string) $optionId;
        }

        return $query === [] ? $url : $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
    }

    /**
     * Prefers the locale's own CMS variant, as CmsGenerator keys it, over the base entry.
     *
     * @param string $profileCode
     * @param string $type
     * @param string $identifier
     * @param string $locale
     * @return string
     */
    private function localizedId(string $profileCode, string $type, string $identifier, string $locale): string
    {
        if ($locale !== '') {
            $id = $this->tracker->findEntityId($profileCode, $type, $identifier . ':' . $locale);
            if ($id !== null) {
                return $id;
            }
        }

        return $this->trackedId($profileCode, $type, $identifier);
    }

    /**
     * @param string $profileCode
     * @param string $type
     * @param string $naturalKey
     * @return string
     */
    private function trackedId(string $profileCode, string $type, string $naturalKey): string
    {
        $id = $this->tracker->findEntityId($profileCode, $type, $naturalKey);
        if ($id === null) {
            throw new \RuntimeException(sprintf('Menu refers to %s "%s", which this profile did not create.', $type, $naturalKey));
        }

        return $id;
    }

    /**
     * Inserts the menu, or rewrites the one already serving these views under this identifier.
     *
     * @param RunContext $context
     * @param string $identifier
     * @param string $title
     * @param array<int, array<string, mixed>> $tree
     * @param int[] $viewIds
     * @param string $locale
     * @return int menu entity id
     */
    private function save(RunContext $context, string $identifier, string $title, array $tree, array $viewIds, string $locale): int
    {
        $connection = $this->resource->getConnection();
        $menuTable = $this->resource->getTableName(self::MENU_TABLE);
        $storeTable = $this->resource->getTableName(self::MENU_STORE_TABLE);
        $row = ['title' => $title, 'identifier' => $identifier, 'is_active' => 1, 'json_structure' => $this->json->serialize($tree)];

        $menuId = (int) $connection->fetchOne(
            $connection->select()
                ->from(['menu' => $menuTable], ['entity_id'])
                ->join(['menu_store' => $storeTable], 'menu.entity_id = menu_store.entity_id', [])
                ->where('menu.identifier = ?', $identifier)
                ->where('menu_store.store_id IN (?)', $viewIds)
                ->limit(1)
        );

        if ($menuId > 0) {
            $connection->update($menuTable, $row, ['entity_id = ?' => $menuId]);
        } else {
            $connection->insert($menuTable, $row);
            $menuId = (int) $connection->lastInsertId($menuTable);
        }
        $connection->insertOnDuplicate(
            $storeTable,
            array_map(static fn (int $viewId): array => ['entity_id' => $menuId, 'store_id' => $viewId], $viewIds)
        );

        $naturalKey = $identifier . ($locale !== '' ? ':' . $locale : '');
        $this->tracker->record($context->runId, $context->profile->getCode(), EntityTracker::TYPE_MENU, (string) $menuId, $naturalKey);

        return $menuId;
    }
}

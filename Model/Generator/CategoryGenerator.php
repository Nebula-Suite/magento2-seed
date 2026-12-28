<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem;
use Magento\Store\Model\StoreManagerInterface;
use Nebula\Seed\Model\Catalog\CategorySnapshot;
use Nebula\Seed\Model\Catalog\CategoryUpdatePlan;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds the category tree from the profile's "categories" definition. Idempotent: a category whose
 * url-key path is already tracked is reused as the parent for its children rather than recreated.
 *
 * A node's `image` is a path inside the profile's media archive, read through the media phase's
 * import link (which therefore runs first) and copied into pub/media/catalog/category.
 *
 * Custom category attributes are set only for the codes the profile whitelists in "category_attributes";
 * a whitelisted code that is not a category attribute on this shop fails the run.
 *
 * A re-seed brings tracked categories up to the profile at store 0: a seeded field takes the new
 * value while it still holds what the seed last wrote (see CategorySnapshot), or while it is empty.
 * A field the merchant changed keeps their value.
 */
class CategoryGenerator implements GeneratorInterface
{
    private const TEXT_FIELDS = ['description', 'short_description', 'meta_title', 'meta_description', 'display_mode'];
    private const IMAGE_DIR = 'catalog/category';

    /** @var array<string, array<string, string>> natural key => seeded values, for the profile being run */
    private array $snapshot = [];

    public function __construct(
        private readonly CategoryInterfaceFactory $categoryFactory,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryResource $categoryResource,
        private readonly StoreManagerInterface $storeManager,
        private readonly EntityTracker $tracker,
        private readonly Filesystem $filesystem,
        private readonly CategorySnapshot $categorySnapshot
    ) {
    }

    public function label(): string
    {
        return 'categories';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $store = $context->getStore();
        $rootId = $store !== null ? $store->rootCategoryId : $this->resolveRootCategoryId();
        $this->snapshot = $this->categorySnapshot->get($context->profile->getCode());
        $count = $this->createTree($context, $context->profile->getCategories(), $rootId, '', $output);
        $this->categorySnapshot->save($context->profile->getCode(), $this->snapshot);
        $output->writeln(sprintf('  <info>%d categories ensured.</info>', $count));
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     */
    private function createTree(
        RunContext $context,
        array $nodes,
        int $parentId,
        string $parentPath,
        OutputInterface $output
    ): int {
        $created = 0;
        $profileCode = $context->profile->getCode();

        foreach ($nodes as $node) {
            $urlKey = (string) ($node['url_key'] ?? '');
            $naturalKey = $parentPath . '/' . $urlKey;

            $existingId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CATEGORY, $naturalKey);
            $updated = $existingId !== null
                ? $this->updateCategory($context, (int) $existingId, $node, $this->snapshot[$naturalKey] ?? [])
                : null;
            if ($updated !== null) {
                $categoryId = (int) $existingId;
                $this->snapshot[$naturalKey] = $updated;
            } else {
                $categoryId = $this->createCategory($context, $node, $parentId);
                $this->snapshot[$naturalKey] = $this->seededValues($context, $node);
                $this->tracker->record(
                    $context->runId,
                    $profileCode,
                    EntityTracker::TYPE_CATEGORY,
                    (string) $categoryId,
                    $naturalKey
                );
                $created++;
            }

            if (is_array($node['children'] ?? null) && $node['children'] !== []) {
                $created += $this->createTree($context, $node['children'], $categoryId, $naturalKey, $output);
            }
        }

        return $created;
    }

    /**
     * @param RunContext $context
     * @param array<string, mixed> $node
     * @param int $parentId
     * @return int id of the saved category
     */
    private function createCategory(RunContext $context, array $node, int $parentId): int
    {
        $parent = $this->categoryRepository->get($parentId);

        // The resource model appends this category's own id to the path and computes the level when it
        // saves a new row. The repository cannot be used for that: it saves a new category with the
        // parent's path and leaves it there, which the Nebula path guard then reports on the repair.
        // is_active, include_in_menu and is_anchor are set EXPLICITLY (not left to the attribute default);
        // only the profile can hide a category from the menu.
        $category = $this->categoryFactory->create();
        $category->setName((string) ($node['name'] ?? 'Unnamed'))
            ->setIsActive(true)
            ->setData('include_in_menu', $this->flag($node, 'include_in_menu'))
            ->setParentId($parentId)
            ->setPath($parent->getPath())
            ->setData('url_key', (string) ($node['url_key'] ?? ''))
            ->setData('is_anchor', $this->flag($node, 'is_anchor'))
            ->setDefaultSortBy((string) ($node['default_sort_by'] ?? 'position'));

        $sortOptions = $this->sortOptions($node);
        if ($sortOptions !== []) {
            $category->setAvailableSortBy($sortOptions);
        }
        foreach (self::TEXT_FIELDS as $field) {
            if (isset($node[$field]) && (string) $node[$field] !== '') {
                $category->setData($field, (string) $node[$field]);
            }
        }
        if (isset($node['image']) && (string) $node['image'] !== '') {
            $category->setData('image', $this->copyImage($context, (string) $node['image']));
        }

        $this->applyCustomAttributes($context, $category, $node);

        $category->setStoreId((int) $this->storeManager->getStore()->getId());
        $this->categoryResource->save($category);

        $expectedPath = $parent->getPath() . '/' . $category->getId();
        if ($category->getPath() !== $expectedPath) {
            throw new \RuntimeException(sprintf(
                'Category "%s" was saved with path "%s", expected "%s".',
                (string) $category->getName(),
                (string) $category->getPath(),
                $expectedPath
            ));
        }

        return (int) $category->getId();
    }

    /**
     * @param RunContext $context
     * @param Category $category
     * @param array<string, mixed> $node
     */
    private function applyCustomAttributes(RunContext $context, Category $category, array $node): void
    {
        foreach ($this->customAttributes($context, $node) as $code => $value) {
            $category->setData($code, $value);
        }
    }

    /**
     * Writes the node's seeded values the merchant has not changed onto a tracked category, at store 0.
     * A tracked category deleted on the shop is left for the caller to recreate, as CMS pages are.
     *
     * @param RunContext $context
     * @param int $categoryId
     * @param array<string, mixed> $node
     * @param array<string, string> $snapshot values the seed last wrote on this category
     * @return array<string, string>|null the category's snapshot after this run, or null when it no longer exists
     */
    private function updateCategory(RunContext $context, int $categoryId, array $node, array $snapshot): ?array
    {
        try {
            $category = $this->categoryRepository->get($categoryId, 0);
        } catch (NoSuchEntityException) {
            return null;
        }
        $shipped = $this->seededValues($context, $node);
        $current = [];
        foreach (array_keys($shipped) as $code) {
            $value = $this->stringValue($category->getData($code));
            if ($value !== '') {
                $current[$code] = $value;
            }
        }

        $plan = CategoryUpdatePlan::plan($shipped, $current, $snapshot);
        foreach ($plan['writes'] as $code => $value) {
            if ($code === 'image') {
                $value = $this->copyImage($context, (string) $node['image']);
            }
            $category->setData($code, $value);
            $this->categoryResource->saveAttribute($category, $code);
        }

        return $plan['snapshot'];
    }

    /**
     * The store 0 values a seed run writes for the node, in the form Magento stores them.
     *
     * @param RunContext $context
     * @param array<string, mixed> $node
     * @return array<string, string> attribute code => value
     */
    private function seededValues(RunContext $context, array $node): array
    {
        $values = [
            'name' => (string) ($node['name'] ?? 'Unnamed'),
            'is_active' => '1',
            'include_in_menu' => (string) $this->flag($node, 'include_in_menu'),
            'is_anchor' => (string) $this->flag($node, 'is_anchor'),
            'default_sort_by' => (string) ($node['default_sort_by'] ?? 'position'),
        ];
        $sortOptions = $this->sortOptions($node);
        if ($sortOptions !== []) {
            $values['available_sort_by'] = implode(',', $sortOptions);
        }
        foreach (self::TEXT_FIELDS as $field) {
            if (isset($node[$field]) && (string) $node[$field] !== '') {
                $values[$field] = (string) $node[$field];
            }
        }
        if (isset($node['image']) && (string) $node['image'] !== '') {
            $values['image'] = basename(trim((string) $node['image'], '/'));
        }
        foreach ($this->customAttributes($context, $node) as $code => $value) {
            $values[$code] = $this->stringValue($value);
        }

        return $values;
    }

    /**
     * @param mixed $value
     * @return string the value as stored, lists comma separated
     */
    private function stringValue(mixed $value): string
    {
        if (is_array($value)) {
            return array_is_list($value) && array_filter($value, 'is_array') === []
                ? implode(',', array_map('strval', $value))
                : (string) json_encode($value);
        }

        return (string) $value;
    }

    /**
     * @param RunContext $context
     * @param array<string, mixed> $node
     * @return array<string, mixed> the node's values for the attributes the profile whitelists
     */
    private function customAttributes(RunContext $context, array $node): array
    {
        $values = [];
        foreach ($context->profile->getCategoryAttributes() as $code) {
            if (!array_key_exists($code, $node)) {
                continue;
            }
            if (!$this->categoryResource->getAttribute($code)) {
                throw new \RuntimeException(sprintf('Profile whitelists category attribute "%s", which does not exist on this shop.', $code));
            }
            $values[$code] = is_bool($node[$code]) ? (int) $node[$code] : $node[$code];
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $node
     * @return string[] attribute codes the shopper can sort by, position when the node names none
     */
    private function sortOptions(array $node): array
    {
        return array_values(array_filter(array_map('strval', (array) ($node['available_sort_by'] ?? []))));
    }

    /**
     * @param array<string, mixed> $node
     * @param string $field
     * @return int 1 unless the profile turns the flag off
     */
    private function flag(array $node, string $field): int
    {
        return array_key_exists($field, $node) ? (int) (bool) $node[$field] : 1;
    }

    /**
     * Copies a profile media image into pub/media/catalog/category. A file already there is kept and
     * left untracked, so clean never removes an image the seed did not put there.
     *
     * @param RunContext $context
     * @param string $image path inside the profile's media archive
     * @return string file name, the value Magento stores for an image in catalog/category
     */
    private function copyImage(RunContext $context, string $image): string
    {
        $image = trim($image, '/');
        if (in_array('..', explode('/', $image), true)) {
            throw new \InvalidArgumentException(sprintf('Category image "%s" climbs out of the profile media.', $image));
        }

        $code = $context->profile->getCode();
        $mediaRoot = rtrim($this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->getAbsolutePath(), '/');
        $source = $mediaRoot . '/' . MediaGenerator::IMPORT_LINK_PREFIX . $code . '/' . $image;
        if (!is_file($source)) {
            throw new \RuntimeException(sprintf(
                'Category image "%s" is not in the profile media (pub/media/%s%s).',
                $image,
                MediaGenerator::IMPORT_LINK_PREFIX,
                $code
            ));
        }

        $name = basename($image);
        $relative = self::IMAGE_DIR . '/' . $name;
        $target = $mediaRoot . '/' . $relative;
        if (file_exists($target)) {
            return $name;
        }

        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Cannot create %s.', $dir));
        }
        if (!copy($source, $target)) {
            throw new \RuntimeException(sprintf('Cannot copy category image to pub/media/%s.', $relative));
        }
        $this->tracker->record($context->runId, $code, EntityTracker::TYPE_CATEGORY_IMAGE, $relative, $relative);

        return $name;
    }

    private function resolveRootCategoryId(): int
    {
        $store = $this->storeManager->getDefaultStoreView();

        return $store !== null ? (int) $store->getRootCategoryId() : 2;
    }
}

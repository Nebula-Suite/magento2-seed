<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Store\Model\StoreManagerInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds the category tree from the profile's "categories" definition. Idempotent: a category whose
 * url-key path is already tracked is reused as the parent for its children rather than recreated.
 */
class CategoryGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly CategoryInterfaceFactory $categoryFactory,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly EntityTracker $tracker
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
        $count = $this->createTree($context, $context->profile->getCategories(), $rootId, '', $output);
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
            if ($existingId !== null) {
                $categoryId = (int) $existingId;
            } else {
                $categoryId = $this->createCategory($node, $parentId);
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

    /** @param array<string, mixed> $node */
    private function createCategory(array $node, int $parentId): int
    {
        $parent = $this->categoryRepository->get($parentId);

        // Set parent_id + parent path; the resource model appends this category's own id to the path
        // and computes level on save. is_active / include_in_menu are set EXPLICITLY (not left to the
        // attribute default) so a category can never be saved inactive or hidden from the menu.
        $category = $this->categoryFactory->create();
        $category->setName((string) ($node['name'] ?? 'Unnamed'))
            ->setIsActive(true)
            ->setData('include_in_menu', 1)
            ->setParentId($parentId)
            ->setPath($parent->getPath())
            ->setData('url_key', (string) ($node['url_key'] ?? ''))
            ->setData('is_anchor', 1)
            ->setAvailableSortBy(['position'])
            ->setDefaultSortBy('position');

        $saved = $this->categoryRepository->save($category);

        // Defensive: guarantee the path ends with the category's own id and level matches its depth,
        // even if a future Magento change stops auto-appending in this flow (the 9fb6af3 failure mode).
        $expectedPath = $parent->getPath() . '/' . $saved->getId();
        if ($saved->getPath() !== $expectedPath) {
            $saved->setPath($expectedPath)
                ->setLevel(substr_count($expectedPath, '/'))
                ->setData('url_key', (string) ($node['url_key'] ?? ''));
            $saved = $this->categoryRepository->save($saved);
        }

        return (int) $saved->getId();
    }

    private function resolveRootCategoryId(): int
    {
        $store = $this->storeManager->getDefaultStoreView();

        return $store !== null ? (int) $store->getRootCategoryId() : 2;
    }
}

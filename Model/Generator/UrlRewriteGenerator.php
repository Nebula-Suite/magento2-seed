<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\CatalogUrlRewrite\Model\CategoryUrlRewriteGenerator;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Post-step: regenerate category URL rewrites for the profile's store view, so category links resolve
 * to pretty SEO paths (grocery-vegetables.html) instead of the id fallback
 * (catalog/category/view/s/.../id/473/).
 *
 * Needed because at category-create time (CLI) the store context defaults to the admin/default store,
 * so the save-time rewrite lands on the wrong store (or none) for the just-created store view. Running
 * once at the end, after the store is fully settled, produces correct per-store rewrites. Only runs for
 * profiles with a store; products already get correct rewrites during creation.
 */
class UrlRewriteGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryUrlRewriteGenerator $categoryUrlRewriteGenerator,
        private readonly UrlPersistInterface $urlPersist,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'url-rewrites';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $store = $context->getStore();
        if ($store === null) {
            $output->writeln('  <comment>No store; skipping url rewrites (default store handles its own).</comment>');
            return;
        }

        $categoryIds = $this->trackedCategoryIds($context->profile->getCode());
        if ($categoryIds === []) {
            return;
        }

        // Clear any stale category rewrites (e.g. a wrong-store one created at save time), then rebuild.
        $this->urlPersist->deleteByData([
            \Magento\UrlRewrite\Service\V1\Data\UrlRewrite::ENTITY_ID => $categoryIds,
            \Magento\UrlRewrite\Service\V1\Data\UrlRewrite::ENTITY_TYPE => CategoryUrlRewriteGenerator::ENTITY_TYPE,
        ]);

        $count = 0;
        foreach ($categoryIds as $id) {
            try {
                $category = $this->categoryRepository->get($id, $store->storeViewId);
                $category->setStoreId($store->storeViewId);
                $rewrites = $this->categoryUrlRewriteGenerator->generate($category);
                $this->urlPersist->replace($rewrites);
                $count += count($rewrites);
            } catch (\Throwable $e) {
                $output->writeln(sprintf('  <comment>Category %d rewrite skipped: %s</comment>', $id, $e->getMessage()));
            }
        }

        $output->writeln(sprintf('  <info>%d category URL rewrites generated for the store.</info>', $count));
    }

    /** @return int[] */
    private function trackedCategoryIds(string $profileCode): array
    {
        $ids = [];
        foreach ($this->tracker->entries($profileCode, null) as $entry) {
            if ($entry['entity_type'] === EntityTracker::TYPE_CATEGORY) {
                $ids[] = (int) $entry['entity_id'];
            }
        }

        return $ids;
    }
}

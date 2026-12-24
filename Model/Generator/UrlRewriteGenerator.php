<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\CatalogUrlRewrite\Model\CategoryUrlRewriteGenerator;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Run\StoreContext;
use Nebula\Seed\Model\Store\ViewUrlRewrites;
use Nebula\Seed\Model\Tracking\EntityTracker;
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
 *
 * Every other view of the run (topology views, a default profile's extra views) and every view the
 * merchant added on the same root category then gets its whole catalog's rewrites the way an admin save
 * of that view would, see {@see ViewUrlRewrites}.
 */
class UrlRewriteGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryUrlRewriteGenerator $categoryUrlRewriteGenerator,
        private readonly UrlPersistInterface $urlPersist,
        private readonly EntityTracker $tracker,
        private readonly ViewUrlRewrites $viewUrlRewrites,
        private readonly StoreManagerInterface $storeManager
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

        $otherViews = array_values(array_unique(array_merge(
            self::otherViewIds($store),
            $this->viewIdsOnRoot($store->rootCategoryId, $store->storeViewId)
        )));
        $this->rebuildPrimary($context, $store, $otherViews, $output);

        foreach ($otherViews as $viewId) {
            $rootId = (int) $this->storeManager->getStore($viewId)->getRootCategoryId();
            $written = $this->viewUrlRewrites->sync($viewId, $rootId);
            $output->writeln($written === 0
                ? sprintf('  <comment>Store view %d URL rewrites already complete.</comment>', $viewId)
                : sprintf('  <info>%d catalog URL rewrites generated for store view %d.</info>', $written, $viewId));
        }
    }

    /**
     * Run views other than the primary one, which the tracked category pass does not cover.
     *
     * @param StoreContext $store
     * @return int[]
     */
    public static function otherViewIds(StoreContext $store): array
    {
        $ids = array_merge(array_keys($store->viewLocales), array_values($store->extraViews));
        $ids = array_values(array_unique(array_map('intval', $ids)));

        return array_values(array_diff($ids, [$store->storeViewId]));
    }

    /**
     * Views that show the run's categories because they share its root, whoever created them.
     *
     * @param int $rootCategoryId
     * @param int $primaryViewId
     * @return int[]
     */
    private function viewIdsOnRoot(int $rootCategoryId, int $primaryViewId): array
    {
        $ids = [];
        foreach ($this->storeManager->getStores() as $view) {
            if ((int) $view->getId() !== $primaryViewId && (int) $view->getRootCategoryId() === $rootCategoryId) {
                $ids[] = (int) $view->getId();
            }
        }

        return $ids;
    }

    /**
     * @param RunContext $context
     * @param StoreContext $store
     * @param int[] $otherViews views synced separately, so the stale-rewrite sweep leaves them alone
     * @param OutputInterface $output
     * @return void
     */
    private function rebuildPrimary(RunContext $context, StoreContext $store, array $otherViews, OutputInterface $output): void
    {
        $categoryIds = $this->trackedCategoryIds($context->profile->getCode());
        if ($categoryIds === []) {
            return;
        }

        // Clear any stale category rewrites (e.g. a wrong-store one created at save time), then rebuild.
        $filter = [
            UrlRewrite::ENTITY_ID => $categoryIds,
            UrlRewrite::ENTITY_TYPE => CategoryUrlRewriteGenerator::ENTITY_TYPE,
        ];
        if ($otherViews !== []) {
            $filter[UrlRewrite::STORE_ID] = array_values(array_diff(
                array_map('intval', array_keys($this->storeManager->getStores(true))),
                $otherViews
            ));
        }
        $this->urlPersist->deleteByData($filter);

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

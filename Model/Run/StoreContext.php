<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Run;

/**
 * Resolved scope a generation run targets when a profile defines a `store` section. Populated by
 * StoreGenerator and read by later phases so categories build under the store's root, and
 * customers/orders/CMS attach to the store view. Absent (null on RunContext) ⇒ phases use the default
 * store, exactly as before multi-store support.
 *
 * The four scalar fields are the PRIMARY scope (where customers, orders and CMS attach). A topology
 * profile (store.json with a `websites` list) additionally carries every website it created in
 * $websiteIds, so the catalog can be assigned to all of them, and every view's locale in
 * $viewLocales for per-view content phases. A default view profile with a `views` list carries the
 * extra views it added to the default group in $extraViews, so config and activation can write at
 * each of them.
 */
class StoreContext
{
    /**
     * @param int[] $websiteIds every website this run targets, primary first
     * @param array<int, string> $viewLocales store view id => locale, primary first
     * @param array<string, int> $extraViews extra view code => store view id, in profile order
     */
    public function __construct(
        public readonly int $websiteId,
        public readonly int $storeGroupId,
        public readonly int $storeViewId,
        public readonly int $rootCategoryId,
        public readonly array $websiteIds = [],
        public readonly array $viewLocales = [],
        public readonly array $extraViews = []
    ) {
    }

    /** @return int[] */
    public function allWebsiteIds(): array
    {
        return $this->websiteIds !== [] ? $this->websiteIds : [$this->websiteId];
    }
}

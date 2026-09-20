<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Run;

/**
 * Resolved scope a generation run targets when a profile defines a `store` section. Populated by
 * StoreGenerator and read by later phases so categories build under the store's root, and
 * customers/orders/CMS attach to the store view. Absent (null on RunContext) ⇒ phases use the default
 * store, exactly as before multi-store support.
 */
class StoreContext
{
    public function __construct(
        public readonly int $websiteId,
        public readonly int $storeGroupId,
        public readonly int $storeViewId,
        public readonly int $rootCategoryId
    ) {
    }
}

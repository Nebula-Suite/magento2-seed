<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Store;

use Magento\Framework\App\ResourceConnection;
use Siteation\Seed\Model\Tracking\EntityTracker;

/**
 * Tells the extra store views a default view profile declares (store.json `views`) apart from views
 * that already exist on the shop under the same code but belong to someone else, so a seed run never
 * adopts, rewrites or later deletes a view it did not create.
 */
class ViewOwnership
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker
    ) {
    }

    /**
     * The extra view codes a store section declares, in profile order.
     *
     * @param array<string, mixed> $store store.json contents
     * @return string[]
     */
    public static function declaredCodes(array $store): array
    {
        if (($store['default'] ?? false) !== true) {
            return [];
        }
        $codes = [];
        foreach ((array) ($store['views'] ?? []) as $view) {
            $code = (string) (((array) $view)['code'] ?? '');
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Codes that exist on the shop without being the view this profile created under that code.
     *
     * @param string $profile profile code
     * @param string[] $codes view codes to check
     * @return string[]
     */
    public function foreignCodes(string $profile, array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $existing = $connection->fetchPairs(
            $connection->select()
                ->from($this->resource->getTableName('store'), ['code', 'store_id'])
                ->where('code IN (?)', $codes)
        );

        $foreign = [];
        foreach ($existing as $code => $storeId) {
            $tracked = $this->tracker->findEntityId($profile, EntityTracker::TYPE_STORE_VIEW, (string) $code);
            if ($tracked === null || (int) $tracked !== (int) $storeId) {
                $foreign[] = (string) $code;
            }
        }

        return $foreign;
    }
}

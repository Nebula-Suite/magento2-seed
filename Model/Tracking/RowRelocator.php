<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Tracking;

use Magento\Framework\App\ResourceConnection;

/**
 * Keeps a profile's per view rows (subscribers, search terms) from multiplying when a rerun has more
 * store views than the run before: a row the profile already owns for the same subject on another
 * view is moved to the wanted view instead of a second one being added. Rows the profile does not
 * track are never touched.
 */
class RowRelocator
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker
    ) {
    }

    /**
     * Moves the profile's own row for the subject to the store view.
     *
     * @param string $profile
     * @param string $entityType a tracker type whose natural key is "<subject>:<store id>"
     * @param string $subject email address or search text
     * @param int $storeId target store view
     * @param string $table table of the tracked rows, without prefix
     * @param string $idColumn primary key column of that table
     * @return bool true when a row was moved
     */
    public function move(string $profile, string $entityType, string $subject, int $storeId, string $table, string $idColumn): bool
    {
        foreach ($this->tracker->entriesOfType($profile, $entityType) as $entry) {
            $key = (string) $entry['natural_key'];
            $split = strrpos($key, ':');
            if ($split === false || substr($key, 0, $split) !== $subject || (int) substr($key, $split + 1) === $storeId) {
                continue;
            }

            $this->resource->getConnection()->update(
                $this->resource->getTableName($table),
                ['store_id' => $storeId],
                [$idColumn . ' = ?' => (int) $entry['entity_id']]
            );
            $this->tracker->rename($profile, $entityType, (string) $entry['entity_id'], $subject . ':' . $storeId);

            return true;
        }

        return false;
    }
}

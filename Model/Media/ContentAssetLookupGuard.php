<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Media;

/**
 * Marks the stretch of a seed run in which core must not resolve content images against the media
 * gallery. Seeded images live under import/seed/ and are never gallery assets, so every lookup would
 * log a CRITICAL NoSuchEntityException.
 */
class ContentAssetLookupGuard
{
    private int $depth = 0;

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function run(callable $callback): mixed
    {
        $this->depth++;
        try {
            return $callback();
        } finally {
            $this->depth--;
        }
    }

    public function isActive(): bool
    {
        return $this->depth > 0;
    }
}

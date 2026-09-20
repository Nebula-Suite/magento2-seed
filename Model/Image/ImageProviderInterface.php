<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Image;

/**
 * A source of pool images for a tag. Implementations are the "acquire" stage (slow/networked/varied);
 * assignment to products is a separate, fast, deterministic stage ({@see ImageAssigner}).
 */
interface ImageProviderInterface
{
    /** Unique provider code used in profile manifests, e.g. "placeholder". */
    public function code(): string;

    /**
     * Ensure up to $count images for $tag exist in $destDir. Should be idempotent (skip files that
     * already exist) and return the number of images now available.
     */
    public function acquire(string $tag, string $query, int $count, string $destDir): int;
}

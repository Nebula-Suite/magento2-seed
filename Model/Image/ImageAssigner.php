<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Image;

/**
 * The image "assign" stage: fast, offline, deterministic. Picks pool images for a product by hashing a
 * stable key (e.g. sku + position), so the same product always gets the same image on every machine.
 */
class ImageAssigner
{
    public function __construct(private readonly ImagePool $pool)
    {
    }

    /** Deterministically pick one pool image path for $tag using $key, or null if the pool is empty. */
    public function pick(string $tag, string $key): ?string
    {
        $files = $this->pool->images($tag);
        if ($files === []) {
            return null;
        }

        $index = (int) (hexdec(substr(hash('sha256', $tag . '|' . $key), 0, 8)) % count($files));

        return $files[$index];
    }

    /**
     * Pick up to $count distinct pool images for a gallery (best effort; may repeat if the pool is
     * smaller than $count).
     *
     * @return string[]
     */
    public function pickMany(string $tag, string $key, int $count): array
    {
        $files = $this->pool->images($tag);
        if ($files === []) {
            return [];
        }

        $picked = [];
        $seen = [];
        for ($i = 0; $i < $count; $i++) {
            $index = (int) (hexdec(substr(hash('sha256', $tag . '|' . $key . '|' . $i), 0, 8)) % count($files));
            $file = $files[$index];
            if (!isset($seen[$file]) || count($seen) >= count($files)) {
                $picked[] = $file;
                $seen[$file] = true;
            }
        }

        return $picked;
    }
}

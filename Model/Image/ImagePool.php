<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Image;

use Magento\Framework\App\Filesystem\DirectoryList;

/**
 * The image "acquire + cache" stage. Pool images live on disk under pub/media/seed/pool/<tag>/
 * (inside the media directory so they can be attached directly via the product media gallery, which
 * rejects paths outside pub/media) and are produced once by a provider, then reused offline.
 * {@see images()} lazily warms a tag with the placeholder provider if nothing has acquired it yet, so
 * generation never fails for a missing tag.
 */
class ImagePool
{
    private const BASE = 'seed/pool';
    private const DEFAULT_COUNT = 6;
    private const DEFAULT_PROVIDER = 'placeholder';

    public function __construct(
        private readonly DirectoryList $directoryList,
        private readonly ImageProviderPool $providers
    ) {
    }

    /** Ensure up to $count images for $tag via $providerCode; returns count available. */
    public function ensure(string $tag, string $query, int $count, string $providerCode): int
    {
        $provider = $this->providers->get($providerCode);

        return $provider->acquire($tag, $query, $count, $this->tagDir($tag));
    }

    /**
     * Absolute paths of pool images for a tag (sorted). Lazily warms with the placeholder provider if
     * the pool is empty.
     *
     * @return string[]
     */
    public function images(string $tag): array
    {
        $files = $this->scan($tag);
        if ($files === []) {
            $this->ensure($tag, $tag, self::DEFAULT_COUNT, self::DEFAULT_PROVIDER);
            $files = $this->scan($tag);
        }

        return $files;
    }

    public function tagDir(string $tag): string
    {
        $root = $this->directoryList->getPath(DirectoryList::MEDIA) . '/' . self::BASE;

        return $root . '/' . $this->slug($tag);
    }

    /** @return string[] */
    private function scan(string $tag): array
    {
        $dir = $this->tagDir($tag);
        if (!is_dir($dir)) {
            return [];
        }
        $files = glob($dir . '/*.{png,jpg,jpeg,webp}', GLOB_BRACE) ?: [];
        sort($files);

        return $files;
    }

    private function slug(string $tag): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $tag), '-'));

        return $slug !== '' ? $slug : 'default';
    }
}

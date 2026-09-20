<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Image\Provider;

use Siteation\Seed\Model\Image\ImageProviderInterface;

/**
 * Placeholder for the live stock-photo provider (Pexels/Unsplash). Wired into the pool so profiles can
 * select "pexels"; not implemented yet. Will fetch by query via the user's own API key and cache into
 * the pool — never repackaged for redistribution. Default profiles use "placeholder".
 */
class PexelsProvider implements ImageProviderInterface
{
    public function code(): string
    {
        return 'pexels';
    }

    public function acquire(string $tag, string $query, int $count, string $destDir): int
    {
        throw new \RuntimeException(
            'The "pexels" image provider is not implemented yet. Use "placeholder", or provide an API '
            . 'key and implement PexelsProvider::acquire().'
        );
    }
}

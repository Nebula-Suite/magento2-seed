<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Image\Provider;

use Siteation\Seed\Model\Image\ImageProviderInterface;

/**
 * Placeholder for the AI image provider. Wired into the pool so profiles can select "ai"; not
 * implemented yet. Will generate owned, style-consistent images per tag via an image model and cache
 * them in the pool. Default profiles use "placeholder".
 */
class AiProvider implements ImageProviderInterface
{
    public function code(): string
    {
        return 'ai';
    }

    public function acquire(string $tag, string $query, int $count, string $destDir): int
    {
        throw new \RuntimeException(
            'The "ai" image provider is not implemented yet. Use "placeholder", or configure an image '
            . 'model and implement AiProvider::acquire().'
        );
    }
}

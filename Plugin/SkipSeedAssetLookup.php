<?php

declare(strict_types=1);

namespace Siteation\Seed\Plugin;

use Siteation\Seed\Model\Media\ContentAssetLookupGuard;

/**
 * Stops core (ExtractAssetsFromContentInterface) from looking up content images as gallery assets while the seed saves or deletes CMS content.
 */
class SkipSeedAssetLookup
{
    public function __construct(private readonly ContentAssetLookupGuard $guard)
    {
    }

    /**
     * @param callable(string): array<int, mixed> $proceed
     * @return array<int, mixed>
     */
    public function aroundExecute(object $subject, callable $proceed, string $content): array
    {
        return $this->guard->isActive() ? [] : $proceed($content);
    }
}

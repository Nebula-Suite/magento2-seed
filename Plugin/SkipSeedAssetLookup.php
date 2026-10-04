<?php

declare(strict_types=1);

namespace Siteation\Seed\Plugin;

use Magento\MediaContentApi\Api\ExtractAssetsFromContentInterface;
use Siteation\Seed\Model\Media\ContentAssetLookupGuard;

/**
 * Stops core from looking up content images as gallery assets while the seed saves CMS content.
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
    public function aroundExecute(ExtractAssetsFromContentInterface $subject, callable $proceed, string $content): array
    {
        return $this->guard->isActive() ? [] : $proceed($content);
    }
}

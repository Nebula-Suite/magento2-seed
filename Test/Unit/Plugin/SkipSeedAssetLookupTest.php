<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Plugin;

use Magento\MediaContentApi\Api\ExtractAssetsFromContentInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Media\ContentAssetLookupGuard;
use Siteation\Seed\Plugin\SkipSeedAssetLookup;

class SkipSeedAssetLookupTest extends TestCase
{
    public function testSkipsLookupWhileGuardIsActive(): void
    {
        $guard = new ContentAssetLookupGuard();
        $plugin = new SkipSeedAssetLookup($guard);
        $subject = $this->createMock(ExtractAssetsFromContentInterface::class);
        $proceedCalls = 0;
        $proceed = static function (string $content) use (&$proceedCalls): array {
            $proceedCalls++;
            return [];
        };

        $result = $guard->run(fn (): array => $plugin->aroundExecute($subject, $proceed, '<img src="import/seed/x.webp">'));

        self::assertSame([], $result);
        self::assertSame(0, $proceedCalls);
    }

    public function testLooksUpAssetsOutsideSeedRuns(): void
    {
        $plugin = new SkipSeedAssetLookup(new ContentAssetLookupGuard());
        $subject = $this->createMock(ExtractAssetsFromContentInterface::class);

        $result = $plugin->aroundExecute($subject, static fn (string $content): array => [7 => 'asset'], 'content');

        self::assertSame([7 => 'asset'], $result);
    }

    public function testGuardResetsAfterAnException(): void
    {
        $guard = new ContentAssetLookupGuard();

        try {
            $guard->run(static function (): void {
                throw new \RuntimeException('save failed');
            });
        } catch (\RuntimeException) {
        }

        self::assertFalse($guard->isActive());
    }
}

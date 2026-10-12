<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit;

use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\CatalogRule\Api\CatalogRuleRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Integration\Api\IntegrationServiceInterface;
use Magento\MediaGalleryApi\Api\DeleteAssetsByPathsInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface as SalesRuleRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\ExtrasRemover;
use Siteation\Seed\Model\Tracking\EntityTracker;

class ExtrasRemoverMediaTest extends TestCase
{
    use TempDir;

    private string $media;

    protected function setUp(): void
    {
        $this->media = $this->tempDir();
    }

    public function testRemovesMarkedCopyWithNonSeedFiles(): void
    {
        $this->put('import/seed/beauty/.seed-copy', "abc\n");
        $this->put('import/seed/beauty/b/p/bp-001.webp', 'image');
        $this->put('import/seed/beauty/own.txt', 'not seed');

        self::assertTrue($this->remover()->remove(EntityTracker::TYPE_MEDIA_LINK, 'x', 'import/seed/beauty'));
        self::assertDirectoryDoesNotExist($this->media . '/import/seed/beauty');
    }

    public function testRemovesLegacySymlinkOnly(): void
    {
        $cache = $this->tempDir();
        $this->put('import/seed/.keep', '');
        symlink($cache, $this->media . '/import/seed/beauty');

        self::assertTrue($this->remover()->remove(EntityTracker::TYPE_MEDIA_LINK, 'x', 'import/seed/beauty'));
        self::assertFalse(is_link($this->media . '/import/seed/beauty'));
        self::assertDirectoryExists($cache);
    }

    public function testLeavesUnmarkedDirectoryAlone(): void
    {
        $this->put('wysiwyg/beauty/banner.webp', 'banner');

        self::assertFalse($this->remover()->remove(EntityTracker::TYPE_MEDIA_LINK, 'x', 'wysiwyg/beauty'));
        self::assertFileExists($this->media . '/wysiwyg/beauty/banner.webp');
    }

    private function put(string $relative, string $content): void
    {
        $path = $this->media . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $content);
    }

    private function remover(): ExtrasRemover
    {
        $directory = $this->createStub(WriteInterface::class);
        $directory->method('getAbsolutePath')->willReturn($this->media . '/');
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($directory);

        return new ExtrasRemover(
            $this->createStub(ResourceConnection::class),
            $this->createStub(GroupRepositoryInterface::class),
            $this->createStub(SalesRuleRepositoryInterface::class),
            $this->createStub(CatalogRuleRepositoryInterface::class),
            $this->createStub(DeleteAssetsByPathsInterface::class),
            $filesystem,
            $this->createStub(IntegrationServiceInterface::class)
        );
    }
}

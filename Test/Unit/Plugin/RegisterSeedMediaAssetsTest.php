<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Plugin;

use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\MediaGalleryApi\Api\Data\AssetInterface;
use Magento\MediaGalleryApi\Api\Data\AssetInterfaceFactory;
use Magento\MediaGalleryApi\Api\GetAssetsByPathsInterface;
use Magento\MediaGalleryApi\Api\SaveAssetsInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\CmsGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Plugin\RegisterSeedMediaAssets;
use Siteation\Seed\Test\Unit\TempDir;
use Symfony\Component\Console\Output\BufferedOutput;

class RegisterSeedMediaAssetsTest extends TestCase
{
    use TempDir;

    public function testRegistersImagesNotYetInTheGallery(): void
    {
        $media = $this->tempDir();
        $this->writeFile($media . '/import/seed/demo/hero.webp', 'x');
        $this->writeFile($media . '/import/seed/demo/sub/logo.png', 'x');
        $this->writeFile($media . '/import/seed/demo/readme.txt', 'x');
        $this->writeFile($media . '/import/seed/demo/known.jpg', 'x');

        $created = [];
        $saved = [];
        $plugin = $this->plugin($media, ['import/seed/demo/known.jpg'], $created, $saved);

        $output = new BufferedOutput();
        $plugin->beforeGenerate($this->createStub(CmsGenerator::class), $this->context('demo'), $output);

        $paths = array_column($created, 'path');
        sort($paths);
        self::assertSame(['import/seed/demo/hero.webp', 'import/seed/demo/sub/logo.png'], $paths);
        self::assertCount(1, $saved);
        self::assertSame('image/webp', $created[array_search('import/seed/demo/hero.webp', array_column($created, 'path'), true)]['contentType']);
        self::assertStringContainsString('2 seed media gallery asset(s) registered', $output->fetch());
    }

    public function testDoesNothingForProfilesWithoutAnEntry(): void
    {
        $media = $this->tempDir();
        $this->writeFile($media . '/import/seed/other/hero.webp', 'x');

        $created = [];
        $saved = [];
        $this->plugin($media, [], $created, $saved)
            ->beforeGenerate($this->createStub(CmsGenerator::class), $this->context('other'), new BufferedOutput());

        self::assertSame([], $created);
        self::assertSame([], $saved);
    }

    public function testToleratesAMissingSeedDirectory(): void
    {
        $created = [];
        $saved = [];
        $this->plugin($this->tempDir(), [], $created, $saved)
            ->beforeGenerate($this->createStub(CmsGenerator::class), $this->context('demo'), new BufferedOutput());

        self::assertSame([], $created);
        self::assertSame([], $saved);
    }

    /**
     * @param string[] $knownPaths Paths the gallery already holds.
     * @param array $created Receives the data of every created asset.
     * @param array $saved Receives every chunk passed to the gallery.
     */
    private function plugin(string $media, array $knownPaths, array &$created, array &$saved): RegisterSeedMediaAssets
    {
        $directory = $this->createStub(ReadInterface::class);
        $directory->method('getAbsolutePath')->willReturnCallback(
            static fn (string $path = ''): string => $media . '/' . ltrim($path, '/')
        );
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryRead')->willReturn($directory);

        $factory = $this->createStub(AssetInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(
            function (array $arguments) use (&$created): AssetInterface {
                $created[] = $arguments['data'] ?? $arguments;

                return $this->createStub(AssetInterface::class);
            }
        );

        $save = $this->createStub(SaveAssetsInterface::class);
        $save->method('execute')->willReturnCallback(static function (array $assets) use (&$saved): void {
            $saved[] = $assets;
        });

        $known = array_map(function (string $path): AssetInterface {
            $asset = $this->createStub(AssetInterface::class);
            $asset->method('getPath')->willReturn($path);

            return $asset;
        }, $knownPaths);
        $lookup = $this->createStub(GetAssetsByPathsInterface::class);
        $lookup->method('execute')->willReturn($known);

        return new RegisterSeedMediaAssets($filesystem, $factory, $save, $lookup, ['demo']);
    }

    private function context(string $code): RunContext
    {
        return new RunContext('run', 1, new Profile(['code' => $code]), '2026-10-01', new SeededRandom(1));
    }
}

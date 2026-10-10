<?php

declare(strict_types=1);

namespace Siteation\Seed\Plugin;

use FilesystemIterator;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\MediaGalleryApi\Api\Data\AssetInterface;
use Magento\MediaGalleryApi\Api\Data\AssetInterfaceFactory;
use Magento\MediaGalleryApi\Api\GetAssetsByPathsInterface;
use Magento\MediaGalleryApi\Api\SaveAssetsInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Siteation\Seed\Model\Generator\CmsGenerator;
use Siteation\Seed\Model\Run\RunContext;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The seed images are linked into pub/media/import/seed/<profile>, which does not register them in the
 * media gallery. Magento_MediaContentCms then logs a CRITICAL for every {{media url}} on every CMS
 * save. Registering them first silences that and lists them in the admin media gallery.
 * The assets are not tracked: the seed teardown deletes the file behind a tracked asset, and these
 * files belong to the shared seed cache.
 */
class RegisterSeedMediaAssets
{
    private const SEED_ROOT = 'import/seed/';
    private const CONTENT_TYPES = [
        'webp' => 'image/webp',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
    ];

    /**
     * @param Filesystem $filesystem
     * @param AssetInterfaceFactory $assetFactory
     * @param SaveAssetsInterface $saveAssets
     * @param GetAssetsByPathsInterface $getAssetsByPaths
     * @param string[] $profiles Codes of the seed profiles this plugin applies to
     */
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly AssetInterfaceFactory $assetFactory,
        private readonly SaveAssetsInterface $saveAssets,
        private readonly GetAssetsByPathsInterface $getAssetsByPaths,
        private readonly array $profiles = []
    ) {
    }

    /**
     * @param CmsGenerator $subject
     * @param RunContext $context
     * @param OutputInterface $output
     * @return null
     */
    public function beforeGenerate(CmsGenerator $subject, RunContext $context, OutputInterface $output)
    {
        if (!in_array($context->profile->getCode(), $this->profiles, true)) {
            return null;
        }

        $assets = $this->unregisteredAssets($context->profile->getCode());
        foreach (array_chunk($assets, 200) as $chunk) {
            $this->saveAssets->execute($chunk);
        }

        $output->writeln(sprintf('  <info>%d seed media gallery asset(s) registered.</info>', count($assets)));

        return null;
    }

    /**
     * @param string $profile
     * @return AssetInterface[]
     */
    private function unregisteredAssets(string $profile): array
    {
        $seedPath = self::SEED_ROOT . $profile;
        $media = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $root = $media->getAbsolutePath($seedPath);
        if (!is_dir($root)) {
            return [];
        }

        $paths = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(rtrim($root, '/') . '/', FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if (isset(self::CONTENT_TYPES[strtolower($file->getExtension())])) {
                $paths[] = $seedPath . '/' . ltrim(substr($file->getPathname(), strlen($root)), '/');
            }
        }

        $known = [];
        foreach (array_chunk($paths, 500) as $chunk) {
            foreach ($this->getAssetsByPaths->execute($chunk) as $asset) {
                $known[$asset->getPath()] = true;
            }
        }

        $assets = [];
        foreach ($paths as $path) {
            if (!isset($known[$path])) {
                $assets[] = $this->createAsset($path, $media->getAbsolutePath($path));
            }
        }

        return $assets;
    }

    /**
     * @param string $path Path relative to pub/media.
     * @param string $absolute
     * @return AssetInterface
     */
    private function createAsset(string $path, string $absolute): AssetInterface
    {
        [$width, $height] = @getimagesize($absolute) ?: [0, 0];

        return $this->assetFactory->create([
            'path' => $path,
            'title' => pathinfo($path, PATHINFO_FILENAME),
            'source' => 'Local',
            'contentType' => self::CONTENT_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))],
            'width' => (int) $width,
            'height' => (int) $height,
            'size' => (int) filesize($absolute),
        ]);
    }
}

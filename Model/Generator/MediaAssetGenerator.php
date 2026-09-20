<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Filesystem;
use Magento\MediaGalleryApi\Api\Data\AssetInterfaceFactory;
use Magento\MediaGalleryApi\Api\GetAssetsByPathsInterface;
use Magento\MediaGalleryApi\Api\SaveAssetsInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fills the new media gallery from extras.media_assets: copies license-clean bundled images into
 * pub/media/wysiwyg/seed/<profile>/ (wysiwyg is a Media Gallery allowed folder; the product image
 * pool is not) and registers each file as an asset. Tracked by path; teardown removes the asset row
 * and the file.
 */
class MediaAssetGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly ComponentRegistrar $componentRegistrar,
        private readonly Filesystem $filesystem,
        private readonly AssetInterfaceFactory $assetFactory,
        private readonly SaveAssetsInterface $saveAssets,
        private readonly GetAssetsByPathsInterface $getAssetsByPaths,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'media-assets';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['media_assets'] ?? []);
        if ($config === []) {
            $output->writeln('  <comment>No media asset config; skipping.</comment>');
            return;
        }

        $count = (int) ($config['count'] ?? 10);
        $sourceTag = (string) ($config['source_tag'] ?? 'wine-red');
        $profileCode = $context->profile->getCode();

        $moduleDir = (string) $this->componentRegistrar->getPath(ComponentRegistrar::MODULE, 'Siteation_Seed');
        $sourceDir = $moduleDir . '/profiles/_bundled/' . $sourceTag;
        $sources = is_dir($sourceDir) ? array_values(array_filter(
            scandir($sourceDir) ?: [],
            static fn (string $file): bool => str_ends_with(strtolower($file), '.jpg')
        )) : [];
        if ($sources === []) {
            $output->writeln(sprintf('  <comment>No bundled images under _bundled/%s; skipping.</comment>', $sourceTag));
            return;
        }

        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $created = 0;

        for ($i = 0; $i < $count; $i++) {
            $source = $sourceDir . '/' . $sources[$i % count($sources)];
            $relative = sprintf('wysiwyg/seed/%s/%02d.jpg', $profileCode, $i + 1);

            if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_MEDIA_ASSET, $relative) !== null) {
                continue;
            }

            $media->getDriver()->createDirectory(dirname($media->getAbsolutePath($relative)));
            $media->getDriver()->copy($source, $media->getAbsolutePath($relative));

            [$width, $height] = getimagesize($media->getAbsolutePath($relative)) ?: [0, 0];
            $asset = $this->assetFactory->create([
                'path' => $relative,
                'title' => sprintf('Seed asset %02d (%s)', $i + 1, $profileCode),
                'source' => 'Local',
                'contentType' => 'image/jpeg',
                'width' => (int) $width,
                'height' => (int) $height,
                'size' => (int) ($media->stat($relative)['size'] ?? 0),
            ]);
            $this->saveAssets->execute([$asset]);

            $saved = $this->getAssetsByPaths->execute([$relative]);
            $assetId = $saved !== [] ? (int) reset($saved)->getId() : 0;
            $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_MEDIA_ASSET, (string) $assetId, $relative);
            $created++;
        }

        $output->writeln(sprintf('  <info>%d media gallery asset(s) registered.</info>', $created));
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Image\Provider;

use Magento\Framework\Component\ComponentRegistrar;
use Siteation\Seed\Model\Image\ImageProviderInterface;

/**
 * Serves a license-clean, version-controlled local image set bundled with the module under
 * profiles/_bundled/<query>/ (e.g. wine-red, wine-white). Copies up to $count images into the pool,
 * offline and deterministic (files are taken in sorted order). The redistributable-set provider.
 */
class BundledProvider implements ImageProviderInterface
{
    public function __construct(private readonly ComponentRegistrar $registrar)
    {
    }

    public function code(): string
    {
        return 'bundled';
    }

    public function acquire(string $tag, string $query, int $count, string $destDir): int
    {
        $sourceName = $query !== '' ? $query : $tag;
        $source = $this->bundledRoot() . '/' . $sourceName;

        if (!is_dir($source)) {
            throw new \RuntimeException(sprintf(
                'Bundled image source "%s" not found at %s. Add images there or use a different provider.',
                $sourceName,
                $source
            ));
        }

        $files = glob($source . '/*.{jpg,jpeg,png,webp}', GLOB_BRACE) ?: [];
        if ($files === []) {
            throw new \RuntimeException(sprintf('Bundled image source "%s" has no images.', $sourceName));
        }
        sort($files);

        if (!is_dir($destDir)) {
            @mkdir($destDir, 0775, true);
        }

        $available = 0;
        foreach ($files as $i => $file) {
            if ($available >= $count) {
                break;
            }
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $dest = $destDir . '/' . sprintf('%02d.%s', $i, $ext);
            if (!is_file($dest)) {
                copy($file, $dest);
            }
            $available++;
        }

        return $available;
    }

    private function bundledRoot(): string
    {
        return $this->registrar->getPath(ComponentRegistrar::MODULE, 'Siteation_Seed') . '/profiles/_bundled';
    }
}

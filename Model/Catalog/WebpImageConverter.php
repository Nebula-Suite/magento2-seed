<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Catalog;

/**
 * Makes WebP product images importable. Magento's import uploader accepts jpg, jpeg, gif and png only,
 * and core GD image handling has no WebP type, so each WebP the CSV references is converted to JPEG
 * (PNG when the file declares alpha) in a work directory, and the CSV is rewritten to match. Other
 * local images the CSV references are copied alongside, so the work directory is a complete import
 * image directory. The source files are never touched.
 */
class WebpImageConverter
{
    public const IMAGE_COLUMNS = ['base_image', 'small_image', 'thumbnail_image', 'swatch_image', 'additional_images'];
    public const IMAGES_SUBDIR = 'images';

    private const MULTI_VALUE_COLUMN = 'additional_images';
    private const MULTI_VALUE_SEPARATOR = ',';
    private const JPEG_QUALITY = 90;

    /**
     * @param string $csvFile ImportExport product CSV
     * @param string $imagesDir absolute directory the CSV image paths are relative to
     * @param string $workDir absolute directory to write the CSV copy and the images/ directory into
     * @return string|null path of the rewritten CSV, or null when the CSV references no WebP image
     */
    public function convert(string $csvFile, string $imagesDir, string $workDir): ?string
    {
        $rows = $this->readRows($csvFile);
        $header = array_shift($rows) ?? [];
        $columns = array_intersect($header, self::IMAGE_COLUMNS);

        $renamed = [];
        foreach ($rows as $row) {
            foreach (array_keys($columns) as $index) {
                foreach ($this->paths((string) ($row[$index] ?? ''), $header[$index]) as $path) {
                    if ($this->isWebp($path)) {
                        $renamed[$path] = null;
                    }
                }
            }
        }
        if ($renamed === []) {
            return null;
        }
        if (!$this->gdSupportsWebp()) {
            throw new \RuntimeException(
                'The product CSV references WebP images but PHP runs GD without WebP support (imagecreatefromwebp is missing).'
            );
        }

        $targetDir = $workDir . '/' . self::IMAGES_SUBDIR;
        foreach ($rows as &$row) {
            foreach (array_keys($columns) as $index) {
                $paths = $this->paths((string) ($row[$index] ?? ''), $header[$index]);
                if ($paths === []) {
                    continue;
                }
                foreach ($paths as &$path) {
                    $path = $this->place($path, $imagesDir, $targetDir, $renamed);
                }
                unset($path);
                $row[$index] = implode(self::MULTI_VALUE_SEPARATOR, $paths);
            }
        }
        unset($row);

        $target = $workDir . '/' . basename($csvFile);
        $this->writeRows($target, [$header, ...$rows]);

        return $target;
    }

    /**
     * Puts one referenced image into the work directory and returns the path the CSV should carry.
     *
     * @param string $path image path as the CSV has it
     * @param string $imagesDir
     * @param string $targetDir
     * @param array<string, string|null> $renamed WebP path => converted path, filled on first conversion
     * @return string
     */
    private function place(string $path, string $imagesDir, string $targetDir, array &$renamed): string
    {
        if ($this->isRemote($path)) {
            return $path;
        }
        if (array_key_exists($path, $renamed) && $renamed[$path] !== null) {
            return $renamed[$path];
        }

        $source = $imagesDir . '/' . ltrim($path, '/');
        if (!is_file($source)) {
            throw new \RuntimeException(sprintf('Image %s referenced by the product CSV not found in %s.', $path, $imagesDir));
        }

        if (!$this->isWebp($path)) {
            $this->ensureDir(dirname($targetDir . '/' . ltrim($path, '/')));
            copy($source, $targetDir . '/' . ltrim($path, '/'));
            return $path;
        }

        $alpha = $this->declaresAlpha($source);
        $converted = substr($path, 0, -strlen('.webp')) . ($alpha ? '.png' : '.jpg');
        $this->writeConverted($source, $targetDir . '/' . ltrim($converted, '/'), $alpha);
        $renamed[$path] = $converted;

        return $converted;
    }

    protected function gdSupportsWebp(): bool
    {
        return function_exists('imagecreatefromwebp');
    }

    private function writeConverted(string $source, string $target, bool $alpha): void
    {
        $image = @imagecreatefromwebp($source);
        if ($image === false) {
            throw new \RuntimeException(sprintf('Cannot decode WebP image %s.', $source));
        }
        $this->ensureDir(dirname($target));

        if ($alpha) {
            imagesavealpha($image, true);
            $written = imagepng($image, $target);
        } else {
            $written = imagejpeg($image, $target, self::JPEG_QUALITY);
        }
        imagedestroy($image);

        if (!$written) {
            throw new \RuntimeException(sprintf('Cannot write converted image %s.', $target));
        }
    }

    /**
     * Reads the alpha flag from the RIFF header instead of scanning pixels: VP8X carries it in its
     * flags byte, VP8L in its header bits, and simple lossy VP8 cannot hold alpha.
     *
     * @param string $file
     * @return bool
     */
    private function declaresAlpha(string $file): bool
    {
        $head = (string) file_get_contents($file, false, null, 0, 30);
        if (strlen($head) < 30 || substr($head, 0, 4) !== 'RIFF' || substr($head, 8, 4) !== 'WEBP') {
            throw new \RuntimeException(sprintf('%s is not a WebP file.', $file));
        }

        return match (substr($head, 12, 4)) {
            'VP8X' => (ord($head[20]) & 0x10) !== 0,
            'VP8L' => ((ord($head[24]) >> 4) & 0x01) === 1,
            default => false,
        };
    }

    /**
     * @param string $value
     * @param string $column
     * @return string[]
     */
    private function paths(string $value, string $column): array
    {
        $parts = $column === self::MULTI_VALUE_COLUMN ? explode(self::MULTI_VALUE_SEPARATOR, $value) : [$value];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
    }

    private function isWebp(string $path): bool
    {
        return !$this->isRemote($path) && str_ends_with(strtolower($path), '.webp');
    }

    private function isRemote(string $path): bool
    {
        return preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) === 1;
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Cannot create %s.', $dir));
        }
    }

    /**
     * @param string $file
     * @return array<int, array<int, string|null>>
     */
    private function readRows(string $file): array
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Cannot read %s.', $file));
        }
        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /**
     * @param string $file
     * @param array<int, array<int, string|null>> $rows
     */
    private function writeRows(string $file, array $rows): void
    {
        $this->ensureDir(dirname($file));
        $handle = fopen($file, 'wb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Cannot write %s.', $file));
        }
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '\\');
        }
        fclose($handle);
    }
}

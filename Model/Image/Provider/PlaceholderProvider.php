<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Image\Provider;

use Siteation\Seed\Model\Image\ImageProviderInterface;

/**
 * Generates deterministic placeholder PNGs with GD — no network, no licensing concerns. The default
 * provider; the real ones (bundled/AI/live) slot in behind the same interface. Background colour and
 * accent are derived from the tag + index, so the same tag always yields the same set of images.
 */
class PlaceholderProvider implements ImageProviderInterface
{
    private const SIZE = 900;

    public function code(): string
    {
        return 'placeholder';
    }

    public function acquire(string $tag, string $query, int $count, string $destDir): int
    {
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0775, true);
        }

        if (!function_exists('imagecreatetruecolor')) {
            throw new \RuntimeException('PHP GD extension is required for the placeholder image provider.');
        }

        $available = 0;
        for ($i = 0; $i < $count; $i++) {
            $path = $destDir . '/' . sprintf('%02d.png', $i);
            if (is_file($path)) {
                $available++;
                continue;
            }
            $this->render($tag, $query, $i, $path);
            $available++;
        }

        return $available;
    }

    private function render(string $tag, string $query, int $index, string $path): void
    {
        $size = self::SIZE;
        $image = imagecreatetruecolor($size, $size);

        [$r, $g, $b] = $this->color($tag . ':' . $index);
        $bg = imagecolorallocate($image, $r, $g, $b);
        imagefilledrectangle($image, 0, 0, $size, $size, $bg);

        // Soft inner panel for contrast.
        $panel = imagecolorallocatealpha($image, 255, 255, 255, 100);
        imagefilledrectangle($image, 80, 80, $size - 80, $size - 80, $panel);

        $ink = imagecolorallocate($image, 30, 35, 40);
        $label = strtoupper($query !== '' ? $query : $tag);
        $sub = '#' . ($index + 1);

        // Built-in GD font 5 scaled by drawing larger via imagestring stacking is limited; keep it
        // simple and legible. (TrueType is available but we avoid a font-file dependency.)
        $this->centerString($image, 5, $label, $size, (int) ($size / 2) - 30, $ink);
        $this->centerString($image, 5, $sub, $size, (int) ($size / 2) + 10, $ink);
        $this->centerString($image, 3, 'sample-data placeholder', $size, $size - 130, $ink);

        imagepng($image, $path);
        imagedestroy($image);
    }

    private function centerString($image, int $font, string $text, int $width, int $y, int $color): void
    {
        $textWidth = imagefontwidth($font) * strlen($text);
        $x = (int) (($width - $textWidth) / 2);
        imagestring($image, $font, $x, $y, $text, $color);
    }

    /** @return array{0:int,1:int,2:int} mid-tone RGB derived from the key */
    private function color(string $key): array
    {
        $hash = hash('sha256', $key);

        return [
            60 + (int) (hexdec(substr($hash, 0, 2)) % 150),
            60 + (int) (hexdec(substr($hash, 2, 2)) % 150),
            60 + (int) (hexdec(substr($hash, 4, 2)) % 150),
        ];
    }
}

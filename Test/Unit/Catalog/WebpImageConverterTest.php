<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Catalog;

use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Catalog\WebpImageConverter;
use Siteation\Seed\Test\Unit\TempDir;

class WebpImageConverterTest extends TestCase
{
    use TempDir;

    private string $imagesDir;
    private string $workDir;
    private string $csv;

    protected function setUp(): void
    {
        $this->imagesDir = $this->tempDir();
        $this->workDir = $this->tempDir() . '/work';
        $this->csv = $this->tempDir() . '/products.csv';
    }

    public function testConvertsOpaqueWebpToJpegAndRewritesEveryImageColumn(): void
    {
        $this->webp('/b/p/front.webp', false);
        $this->webp('/b/p/side.webp', false);
        $this->writeFile($this->imagesDir . '/b/p/back.jpg', 'jpeg bytes');
        $this->writeCsv([
            ['sku', 'base_image', 'small_image', 'additional_images', 'name'],
            ['FX-1', '/b/p/front.webp', '/b/p/front.webp', '/b/p/side.webp,/b/p/back.jpg,https://cdn.test/x.webp', 'Front.webp'],
        ]);

        $target = (new WebpImageConverter())->convert($this->csv, $this->imagesDir, $this->workDir);

        self::assertSame($this->workDir . '/products.csv', $target);
        self::assertSame([
            ['sku', 'base_image', 'small_image', 'additional_images', 'name'],
            ['FX-1', '/b/p/front.jpg', '/b/p/front.jpg', '/b/p/side.jpg,/b/p/back.jpg,https://cdn.test/x.webp', 'Front.webp'],
        ], $this->readCsv($target));
        self::assertSame(IMAGETYPE_JPEG, getimagesize($this->workDir . '/images/b/p/front.jpg')[2]);
        self::assertSame(IMAGETYPE_JPEG, getimagesize($this->workDir . '/images/b/p/side.jpg')[2]);
        self::assertSame('jpeg bytes', file_get_contents($this->workDir . '/images/b/p/back.jpg'));
        self::assertFileExists($this->imagesDir . '/b/p/front.webp');
    }

    public function testFailsClearlyWhenGdLacksWebpSupport(): void
    {
        $this->webp('/b/p/front.webp', false);
        $this->writeCsv([['sku', 'base_image'], ['FX-1', '/b/p/front.webp']]);
        $converter = new class () extends WebpImageConverter {
            protected function gdSupportsWebp(): bool
            {
                return false;
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GD without WebP support');

        $converter->convert($this->csv, $this->imagesDir, $this->workDir);
    }

    public function testDoesNotRequireWebpSupportWhenNoWebpIsReferenced(): void
    {
        $this->writeFile($this->imagesDir . '/b/p/back.jpg', 'jpeg bytes');
        $this->writeCsv([['sku', 'base_image'], ['FX-1', '/b/p/back.jpg']]);
        $converter = new class () extends WebpImageConverter {
            protected function gdSupportsWebp(): bool
            {
                return false;
            }
        };

        self::assertNull($converter->convert($this->csv, $this->imagesDir, $this->workDir));
    }

    public function testConvertsWebpWithAlphaToPngKeepingTransparency(): void
    {
        $this->webp('/b/p/cutout.webp', true);
        $this->writeCsv([['sku', 'base_image'], ['FX-1', '/b/p/cutout.webp']]);

        $target = (new WebpImageConverter())->convert($this->csv, $this->imagesDir, $this->workDir);

        self::assertSame('/b/p/cutout.png', $this->readCsv($target)[1][1]);
        $png = $this->workDir . '/images/b/p/cutout.png';
        self::assertSame(IMAGETYPE_PNG, getimagesize($png)[2]);
        $image = imagecreatefrompng($png);
        self::assertSame(127, (imagecolorat($image, 0, 0) >> 24) & 0x7F);
    }

    public function testLeavesACsvWithoutWebpAlone(): void
    {
        $this->writeFile($this->imagesDir . '/b/p/back.jpg', 'jpeg bytes');
        $this->writeCsv([['sku', 'base_image'], ['FX-1', '/b/p/back.jpg']]);

        self::assertNull((new WebpImageConverter())->convert($this->csv, $this->imagesDir, $this->workDir));
        self::assertDirectoryDoesNotExist($this->workDir);
    }

    public function testRefusesAMissingReferencedImage(): void
    {
        $this->writeCsv([['sku', 'base_image'], ['FX-1', '/b/p/gone.webp']]);

        $this->expectExceptionMessage('Image /b/p/gone.webp referenced by the product CSV not found');
        (new WebpImageConverter())->convert($this->csv, $this->imagesDir, $this->workDir);
    }

    private function webp(string $path, bool $alpha): void
    {
        $image = imagecreatetruecolor(8, 8);
        if ($alpha) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
            imagefilledrectangle($image, 4, 4, 7, 7, imagecolorallocatealpha($image, 200, 0, 0, 0));
        } else {
            imagefill($image, 0, 0, imagecolorallocate($image, 200, 100, 0));
        }
        $file = $this->imagesDir . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        imagewebp($image, $file, $alpha ? 100 : 80);
    }

    /**
     * @param array<int, string[]> $rows
     */
    private function writeCsv(array $rows): void
    {
        $handle = fopen($this->csv, 'wb');
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '\\');
        }
        fclose($handle);
    }

    /**
     * @return array<int, array<int, string|null>>
     */
    private function readCsv(string $file): array
    {
        $rows = [];
        $handle = fopen($file, 'rb');
        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }
}

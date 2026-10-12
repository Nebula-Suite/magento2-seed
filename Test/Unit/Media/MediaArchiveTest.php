<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Media;

use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Media\MediaArchive;
use Siteation\Seed\Test\Unit\TempDir;

class MediaArchiveTest extends TestCase
{
    use TempDir {
        tearDown as private removeTempDirs;
    }

    private string $cache;
    private string $archive;
    private string $sha256;

    protected function setUp(): void
    {
        $this->cache = $this->tempDir();
        $source = $this->tempDir();
        $this->writeFile($source . '/b/p/bp-001.webp', 'image');
        $this->writeFile($source . '/wysiwyg/banner.webp', 'banner');

        $this->archive = $this->tempDir() . '/beauty-media.tar.gz';
        exec(sprintf('tar -czf %s -C %s b wysiwyg', escapeshellarg($this->archive), escapeshellarg($source)));
        $this->sha256 = hash_file('sha256', $this->archive);
    }

    protected function tearDown(): void
    {
        putenv('SEED_MEDIA_ARCHIVE');
        $this->removeTempDirs();
    }

    public function testExtractsVerifiedArchiveIntoCache(): void
    {
        $files = (new MediaArchive($this->cache))->ensure('beauty', $this->archive, $this->sha256);

        self::assertSame($this->cache . '/beauty/' . $this->sha256 . '/files', $files);
        self::assertSame('image', file_get_contents($files . '/b/p/bp-001.webp'));
        self::assertFileDoesNotExist($this->cache . '/beauty/' . $this->sha256 . '/beauty-media.tar.gz');
    }

    public function testExtractedFilesGetCurrentMtime(): void
    {
        $source = $this->tempDir();
        $this->writeFile($source . '/b/old.webp', 'old');
        touch($source . '/b/old.webp', 0);
        $archive = $this->tempDir() . '/epoch-media.tar.gz';
        exec(sprintf('tar -czf %s -C %s b', escapeshellarg($archive), escapeshellarg($source)));

        $files = (new MediaArchive($this->cache))->ensure('beauty', $archive, hash_file('sha256', $archive));

        self::assertGreaterThan(time() - 60, filemtime($files . '/b/old.webp'));
    }

    public function testSecondInstallReusesCacheWithoutSource(): void
    {
        $archive = new MediaArchive($this->cache);
        $archive->ensure('beauty', 'file://' . $this->archive, $this->sha256);
        unlink($this->archive);

        $files = $archive->ensure('beauty', 'file://' . $this->archive, $this->sha256);

        self::assertFileExists($files . '/wysiwyg/banner.webp');
    }

    public function testRefetchesWhenCachedFilesAreGone(): void
    {
        $archive = new MediaArchive($this->cache);
        $files = $archive->ensure('beauty', 'file://' . $this->archive, $this->sha256);
        exec('rm -rf ' . escapeshellarg($files));

        $files = $archive->ensure('beauty', 'file://' . $this->archive, $this->sha256);

        self::assertFileExists($files . '/wysiwyg/banner.webp');
    }

    public function testRejectsChecksumMismatchAndCachesNothing(): void
    {
        $wrong = str_repeat('0', 64);
        try {
            (new MediaArchive($this->cache))->ensure('beauty', $this->archive, $wrong);
            self::fail('A checksum mismatch must throw.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('expected ' . $wrong, $e->getMessage());
        }

        self::assertFileDoesNotExist($this->cache . '/beauty/' . $wrong . '/files');
        self::assertFileDoesNotExist($this->cache . '/beauty/' . $wrong . '/.complete');
    }

    public function testLocalArchiveEnvReplacesSourceWhenChecksumMatches(): void
    {
        putenv('SEED_MEDIA_ARCHIVE=' . $this->archive);

        $files = (new MediaArchive($this->cache))->ensure(
            'beauty',
            'https://github.com/acme/private/releases/download/v1/beauty-media.tar.gz',
            $this->sha256
        );

        self::assertSame('banner', file_get_contents($files . '/wysiwyg/banner.webp'));
    }

    public function testLocalArchiveEnvIsStillCheckedAgainstChecksum(): void
    {
        putenv('SEED_MEDIA_ARCHIVE=' . $this->archive);
        $wrong = str_repeat('0', 64);

        try {
            (new MediaArchive($this->cache))->ensure('beauty', 'https://example.test/media.tar.gz', $wrong);
            self::fail('A checksum mismatch must throw.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('expected ' . $wrong, $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->cache . '/beauty/' . $wrong . '/files');
    }

    public function testRejectsMalformedChecksum(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new MediaArchive($this->cache))->ensure('beauty', $this->archive, 'abc');
    }

    public function testRejectsMissingRelativeSource(): void
    {
        $this->expectExceptionMessage('not found');
        (new MediaArchive($this->cache))->ensure('beauty', 'media.tar.gz', $this->sha256);
    }

    public function testPurgeRemovesOnlyThatProfile(): void
    {
        $archive = new MediaArchive($this->cache);
        $archive->ensure('beauty', $this->archive, $this->sha256);
        mkdir($this->cache . '/kabu');

        self::assertTrue($archive->purge('beauty'));
        self::assertDirectoryDoesNotExist($this->cache . '/beauty');
        self::assertDirectoryExists($this->cache . '/kabu');
        self::assertFalse($archive->purge('../kabu'));
    }
}

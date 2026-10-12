<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\MediaGenerator;
use Siteation\Seed\Model\Media\MediaArchive;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Siteation\Seed\Test\Unit\TempDir;
use Symfony\Component\Console\Output\NullOutput;

class MediaGeneratorTest extends TestCase
{
    use TempDir;

    private string $media;
    private string $profileDir;
    private string $sha256;

    protected function setUp(): void
    {
        $this->media = $this->tempDir();
        $this->profileDir = $this->tempDir();
        $source = $this->tempDir();
        $this->writeFile($source . '/b/p/bp-001.webp', 'image');
        $this->writeFile($source . '/wysiwyg/banner.webp', 'banner');
        exec(sprintf(
            'tar -czf %s -C %s b wysiwyg',
            escapeshellarg($this->profileDir . '/media.tar.gz'),
            escapeshellarg($source)
        ));
        $this->sha256 = hash_file('sha256', $this->profileDir . '/media.tar.gz');
    }

    public function testLinksArchiveAndTracksEveryLink(): void
    {
        $recorded = [];
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key) use (&$recorded): void {
                $recorded[] = [$profile, $type, $key];
            }
        );

        $this->generator($tracker)->generate($this->context(['wysiwyg' => 'wysiwyg/beauty']), new NullOutput());

        self::assertSame('image', file_get_contents($this->media . '/import/seed/beauty/b/p/bp-001.webp'));
        self::assertSame('banner', file_get_contents($this->media . '/wysiwyg/beauty/banner.webp'));
        self::assertFalse(is_link($this->media . '/wysiwyg/beauty'));
        self::assertSame([
            ['beauty', EntityTracker::TYPE_MEDIA_LINK, 'import/seed/beauty'],
            ['beauty', EntityTracker::TYPE_MEDIA_LINK, 'wysiwyg/beauty'],
        ], $recorded);
    }

    public function testCopiesRealFilesThatSurviveCachePurge(): void
    {
        $cache = $this->tempDir();
        $generator = $this->generator($this->createStub(EntityTracker::class), $cache);
        $generator->generate($this->context([]), new NullOutput());
        (new MediaArchive($cache))->purge('beauty');

        self::assertFalse(is_link($this->media . '/import/seed/beauty'));
        self::assertSame('image', file_get_contents($this->media . '/import/seed/beauty/b/p/bp-001.webp'));
    }

    public function testRerunKeepsExistingCopy(): void
    {
        $generator = $this->generator($this->createStub(EntityTracker::class));
        $generator->generate($this->context([]), new NullOutput());
        $marker = $this->media . '/import/seed/beauty/b/p/bp-001.webp';
        touch($marker, 1000);
        $generator->generate($this->context([]), new NullOutput());

        self::assertSame(1000, filemtime($marker));
    }

    public function testRerunRestoresMissingFile(): void
    {
        $generator = $this->generator($this->createStub(EntityTracker::class));
        $generator->generate($this->context([]), new NullOutput());
        unlink($this->media . '/import/seed/beauty/b/p/bp-001.webp');
        $generator->generate($this->context([]), new NullOutput());

        self::assertSame('image', file_get_contents($this->media . '/import/seed/beauty/b/p/bp-001.webp'));
    }

    public function testReplacesLegacySymlinkWithCopy(): void
    {
        $old = $this->tempDir();
        mkdir($this->media . '/import/seed', 0775, true);
        symlink($old, $this->media . '/import/seed/beauty');

        $this->generator($this->createStub(EntityTracker::class))->generate($this->context([]), new NullOutput());

        self::assertFalse(is_link($this->media . '/import/seed/beauty'));
        self::assertFileExists($this->media . '/import/seed/beauty/b/p/bp-001.webp');
    }

    public function testChangedSha256ReplacesCopy(): void
    {
        $generator = $this->generator($this->createStub(EntityTracker::class));
        $generator->generate($this->context([]), new NullOutput());
        $this->writeFile($this->media . '/import/seed/beauty/stale.webp', 'stale');

        $this->rebuildArchive('image v2');
        $generator->generate($this->context([]), new NullOutput());

        self::assertSame('image v2', file_get_contents($this->media . '/import/seed/beauty/b/p/bp-001.webp'));
        self::assertFileDoesNotExist($this->media . '/import/seed/beauty/stale.webp');
        self::assertSame($this->sha256 . "\n", file_get_contents($this->media . '/import/seed/beauty/.seed-copy'));
    }

    public function testRerunFinishesInterruptedCopy(): void
    {
        $target = $this->media . '/import/seed/beauty';
        $this->writeFile($target . '/.seed-copy', "pending\n");
        $this->writeFile($target . '/b/p/bp-001.webp', 'half');
        $this->writeFile($target . '/leftover.webp', 'leftover');

        $this->generator($this->createStub(EntityTracker::class))->generate($this->context([]), new NullOutput());

        self::assertSame('image', file_get_contents($target . '/b/p/bp-001.webp'));
        self::assertFileDoesNotExist($target . '/leftover.webp');
        self::assertSame($this->sha256 . "\n", file_get_contents($target . '/.seed-copy'));
    }

    public function testRerunAfterFailedCopyIsNotRefused(): void
    {
        $cache = $this->tempDir();
        $generator = $this->generator($this->createStub(EntityTracker::class), $cache);
        $generator->generate($this->context([]), new NullOutput());
        $this->removeTree($this->media . '/import');
        $source = $cache . '/beauty/' . $this->sha256 . '/files/b/p/bp-001.webp';
        chmod($source, 0000);

        try {
            @$generator->generate($this->context([]), new NullOutput());
            self::fail('Copying an unreadable file should fail.');
        } catch (\RuntimeException) {
            chmod($source, 0644);
        }
        $generator->generate($this->context([]), new NullOutput());

        self::assertSame('image', file_get_contents($this->media . '/import/seed/beauty/b/p/bp-001.webp'));
    }

    public function testFailsLoudlyWhenCachedSourceIsGone(): void
    {
        $cache = $this->tempDir();
        $generator = $this->generator($this->createStub(EntityTracker::class), $cache);
        $generator->generate($this->context(['wysiwyg' => 'wysiwyg/beauty']), new NullOutput());
        $this->removeTree($cache . '/beauty/' . $this->sha256 . '/files/wysiwyg');
        $this->removeTree($this->media . '/wysiwyg');

        $this->expectExceptionMessage('no "wysiwyg" directory');
        $generator->generate($this->context(['wysiwyg' => 'wysiwyg/beauty']), new NullOutput());
    }

    public function testRefusesToReplaceRealDirectory(): void
    {
        mkdir($this->media . '/wysiwyg/beauty', 0775, true);

        $this->expectExceptionMessage('not a seed copy');
        $this->generator($this->createStub(EntityTracker::class))
            ->generate($this->context(['wysiwyg' => 'wysiwyg/beauty']), new NullOutput());
    }

    public function testRefusesLinkClimbingOutOfMedia(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->generator($this->createStub(EntityTracker::class))
            ->generate($this->context(['wysiwyg' => '../app']), new NullOutput());
    }

    private function rebuildArchive(string $image): void
    {
        $source = $this->tempDir();
        $this->writeFile($source . '/b/p/bp-001.webp', $image);
        $this->writeFile($source . '/wysiwyg/banner.webp', 'banner');
        exec(sprintf(
            'tar -czf %s -C %s b wysiwyg',
            escapeshellarg($this->profileDir . '/media.tar.gz'),
            escapeshellarg($source)
        ));
        $this->sha256 = hash_file('sha256', $this->profileDir . '/media.tar.gz');
    }

    private function removeTree(string $dir): void
    {
        exec('rm -rf ' . escapeshellarg($dir));
    }

    private function generator(EntityTracker $tracker, string $cache = ''): MediaGenerator
    {
        $directory = $this->createStub(WriteInterface::class);
        $directory->method('getAbsolutePath')->willReturn($this->media . '/');
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($directory);

        return new MediaGenerator(new MediaArchive($cache !== '' ? $cache : $this->tempDir()), $filesystem, $tracker);
    }

    /** @param array<string, string> $links */
    private function context(array $links): RunContext
    {
        $media = ['url' => 'media.tar.gz', 'sha256' => $this->sha256, 'links' => $links];
        $profile = new Profile(['code' => 'beauty', 'media' => $media], $this->profileDir);

        return new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
    }
}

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
        self::assertTrue(is_link($this->media . '/wysiwyg/beauty'));
        self::assertSame([
            ['beauty', EntityTracker::TYPE_MEDIA_LINK, 'import/seed/beauty'],
            ['beauty', EntityTracker::TYPE_MEDIA_LINK, 'wysiwyg/beauty'],
        ], $recorded);
    }

    public function testRerunKeepsExistingLink(): void
    {
        $generator = $this->generator($this->createStub(EntityTracker::class));
        $generator->generate($this->context([]), new NullOutput());
        $generator->generate($this->context([]), new NullOutput());

        self::assertTrue(is_link($this->media . '/import/seed/beauty'));
    }

    public function testRefusesToReplaceRealDirectory(): void
    {
        mkdir($this->media . '/wysiwyg/beauty', 0775, true);

        $this->expectExceptionMessage('not a seed link');
        $this->generator($this->createStub(EntityTracker::class))
            ->generate($this->context(['wysiwyg' => 'wysiwyg/beauty']), new NullOutput());
    }

    public function testRefusesLinkClimbingOutOfMedia(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->generator($this->createStub(EntityTracker::class))
            ->generate($this->context(['wysiwyg' => '../app']), new NullOutput());
    }

    private function generator(EntityTracker $tracker): MediaGenerator
    {
        $directory = $this->createStub(WriteInterface::class);
        $directory->method('getAbsolutePath')->willReturn($this->media . '/');
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($directory);

        return new MediaGenerator(new MediaArchive($this->tempDir()), $filesystem, $tracker);
    }

    /** @param array<string, string> $links */
    private function context(array $links): RunContext
    {
        $media = ['url' => 'media.tar.gz', 'sha256' => $this->sha256, 'links' => $links];
        $profile = new Profile(['code' => 'beauty', 'media' => $media], $this->profileDir);

        return new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
    }
}

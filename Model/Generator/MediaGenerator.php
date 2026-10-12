<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Siteation\Seed\Model\Media\MediaArchive;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Links a profile's media archive into pub/media. media.json:
 *
 *   { "url": "https://.../beauty-media.tar.zst", "sha256": "...", "links": { "wysiwyg": "wysiwyg/beauty" } }
 *
 * `url` may also be a path relative to the profile directory. The whole archive is always linked at
 * pub/media/import/seed/<profile>, which declared products read their images from; `links` adds
 * archive subdirectories at other pub/media paths. Every link is a tracked symlink into the machine
 * cache, so clean removes the links and never a real file.
 */
class MediaGenerator implements GeneratorInterface
{
    public const IMPORT_LINK_PREFIX = 'import/seed/';
    public const COPY_MARKER = '.seed-copy';
    private const PENDING = 'pending';

    public function __construct(
        private readonly MediaArchive $archive,
        private readonly Filesystem $filesystem,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'media';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $media = (array) $context->profile->get('media', []);
        if ($media === []) {
            $output->writeln('  <comment>No media archive; skipping.</comment>');
            return;
        }

        $profile = $context->profile;
        $url = (string) ($media['url'] ?? '');
        if ($url !== '' && !preg_match('#^([a-z][a-z0-9+.-]*:|/)#i', $url)) {
            $url = $profile->resolveFile($url);
        }

        $cached = $this->archive->ensure($profile->getCode(), $url, (string) ($media['sha256'] ?? ''));
        $output->writeln(sprintf('  Archive cached at %s', $cached));

        $links = ['' => self::IMPORT_LINK_PREFIX . $profile->getCode()];
        foreach ((array) ($media['links'] ?? []) as $source => $target) {
            $links[$this->relative((string) $source, 'media.links key')] = $this->relative((string) $target, 'media.links value');
        }

        $mediaRoot = rtrim($this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->getAbsolutePath(), '/');
        foreach ($links as $source => $target) {
            $from = $source === '' ? $cached : $cached . '/' . $source;
            if (!is_dir($from)) {
                throw new \RuntimeException(sprintf('Media archive has no "%s" directory to copy.', $source));
            }

            $this->copy($from, $mediaRoot . '/' . $target, $target, strtolower((string) ($media['sha256'] ?? '')));
            $this->tracker->record($context->runId, $profile->getCode(), EntityTracker::TYPE_MEDIA_LINK, $target, $target);
            $output->writeln(sprintf('  pub/media/%s <- %s', $target, $from));
        }
    }

    /**
     * Copies the cache directory into pub/media as real files, so the web user never depends on the
     * CLI user's cache. A marker file tells our copy from foreign content: it holds the archive sha256, or `pending` while a copy is unfinished.
     *
     * @param string $from cache directory
     * @param string $to absolute path under pub/media
     * @param string $target the same path relative to pub/media, for messages
     * @param string $sha256 archive checksum the copy must match
     */
    private function copy(string $from, string $to, string $target, string $sha256): void
    {
        $marker = $to . '/' . self::COPY_MARKER;
        if (is_link($to)) {
            unlink($to); // legacy link into the cache
        } elseif (file_exists($to) && !is_file($marker)) {
            throw new \RuntimeException(sprintf('pub/media/%s already exists and is not a seed copy; refusing to replace it.', $target));
        }

        // The pending marker goes down before any file, so an interrupted run leaves a copy the next run
        // recognises and redoes instead of refusing it as foreign content.
        $current = is_file($marker) ? trim((string) file_get_contents($marker)) : '';
        if ($current !== $sha256) {
            $this->makeDir($to);
            file_put_contents($marker, self::PENDING . "\n");
            $this->removeContents($to);
        }

        $this->copyTree($from, $to);
        file_put_contents($marker, $sha256 . "\n");
    }

    /**
     * Copies files that are missing or differ in size; symlinks inside the archive are skipped.
     *
     * @param string $from
     * @param string $to
     */
    private function copyTree(string $from, string $to): void
    {
        $this->makeDir($to);
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isLink()) {
                continue;
            }
            $path = $to . '/' . $items->getSubPathname();
            if ($item->isDir()) {
                $this->makeDir($path);
            } elseif (!is_file($path) || filesize($path) !== $item->getSize()) {
                if (!copy($item->getPathname(), $path)) {
                    throw new \RuntimeException(sprintf('Cannot copy %s to %s.', $item->getPathname(), $path));
                }
            }
        }
    }

    private function makeDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Cannot create %s.', $dir));
        }
    }

    private function removeContents(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->getPathname() === $dir . '/' . self::COPY_MARKER) {
                continue;
            }
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
    }

    private function relative(string $path, string $field): string
    {
        $path = trim($path, '/');
        if ($path === '' && $field === 'media.links value') {
            throw new \InvalidArgumentException('A media link cannot replace pub/media itself.');
        }
        if (in_array('..', explode('/', $path), true)) {
            throw new \InvalidArgumentException(sprintf('%s "%s" climbs out of its directory.', $field, $path));
        }

        return $path;
    }
}

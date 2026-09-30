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
                throw new \RuntimeException(sprintf('Media archive has no "%s" directory to link.', $source));
            }

            $this->link($from, $mediaRoot . '/' . $target, $target);
            $this->tracker->record($context->runId, $profile->getCode(), EntityTracker::TYPE_MEDIA_LINK, $target, $target);
            $output->writeln(sprintf('  pub/media/%s -> %s', $target, $from));
        }
    }

    /**
     * @param string $from cache directory
     * @param string $to absolute link path under pub/media
     * @param string $target the same path relative to pub/media, for messages
     */
    private function link(string $from, string $to, string $target): void
    {
        if (is_link($to)) {
            if (readlink($to) === $from) {
                return;
            }
            unlink($to); // a stale link from an earlier archive version of this profile
        } elseif (file_exists($to)) {
            throw new \RuntimeException(sprintf('pub/media/%s already exists and is not a seed link; refusing to replace it.', $target));
        }

        $parent = dirname($to);
        if (!is_dir($parent) && !mkdir($parent, 0775, true) && !is_dir($parent)) {
            throw new \RuntimeException(sprintf('Cannot create %s.', $parent));
        }
        if (!symlink($from, $to)) {
            throw new \RuntimeException(sprintf('Cannot link pub/media/%s.', $target));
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

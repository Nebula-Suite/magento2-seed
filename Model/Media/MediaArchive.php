<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Media;

use Symfony\Component\Process\Process;

/**
 * Fetches a profile's media archive once per machine into a cache keyed by its sha256, verifies it
 * and extracts it. Installs on the same machine reuse the extracted copy, so a multi-GB archive is
 * downloaded once, not per shop.
 *
 * Cache root: the `cacheRoot` argument, else $SEED_MEDIA_CACHE, else ~/.cache/siteation-seed.
 * $SEED_MEDIA_ARCHIVE replaces the profile's source with a local file, still checked against the
 * profile's sha256, so a private release works without a token or editing the profile.
 */
class MediaArchive
{
    private const COMPLETE_MARKER = '.complete';

    private readonly GithubRelease $githubRelease;

    /**
     * @param string $cacheRoot
     * @param GithubRelease|null $githubRelease
     */
    public function __construct(
        private readonly string $cacheRoot = '',
        ?GithubRelease $githubRelease = null
    ) {
        // An object default would be var_exported into compiled DI metadata, which fatals on __set_state.
        $this->githubRelease = $githubRelease ?? new GithubRelease();
    }

    /**
     * Returns the extracted archive directory, downloading and extracting only on a cache miss.
     *
     * @param string $profile profile code, the first cache level
     * @param string $source http(s) or file:// url, or an absolute local path; GitHub release urls
     *     download through the API with $GITHUB_TOKEN. Ignored when $SEED_MEDIA_ARCHIVE is set.
     * @param string $sha256 expected checksum of the archive file
     * @return string absolute directory holding the archive contents
     */
    public function ensure(string $profile, string $source, string $sha256): string
    {
        $sha256 = strtolower($sha256);
        if (!preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            throw new \InvalidArgumentException(sprintf('media.sha256 "%s" is not a sha256 hex digest.', $sha256));
        }
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $profile)) {
            throw new \InvalidArgumentException(sprintf('Profile code "%s" cannot name a cache directory.', $profile));
        }

        $override = getenv('SEED_MEDIA_ARCHIVE');
        if (is_string($override) && $override !== '') {
            $source = $override;
        }

        $dir = $this->cacheRoot() . '/' . $profile . '/' . $sha256;
        $files = $dir . '/files';
        if (is_file($dir . '/' . self::COMPLETE_MARKER) && is_dir($files)) {
            return $files;
        }

        $this->makeDir($dir);
        $archive = $dir . '/' . $this->archiveName($source);
        $this->fetch($source, $archive);

        $actual = hash_file('sha256', $archive);
        if ($actual !== $sha256) {
            unlink($archive);
            throw new \RuntimeException(sprintf(
                'Media archive %s has sha256 %s, expected %s.',
                $source,
                (string) $actual,
                $sha256
            ));
        }

        $this->extract($archive, $files);
        unlink($archive);
        touch($dir . '/' . self::COMPLETE_MARKER);

        return $files;
    }

    /**
     * Deletes every cached archive of a profile.
     *
     * @param string $profile
     * @return bool whether anything was removed
     */
    public function purge(string $profile): bool
    {
        $dir = $this->cacheRoot() . '/' . $profile;
        if ($profile === '' || str_contains($profile, '/') || str_contains($profile, '..') || !is_dir($dir)) {
            return false;
        }

        $this->removeTree($dir);

        return true;
    }

    public function cacheRoot(): string
    {
        if ($this->cacheRoot !== '') {
            return rtrim($this->cacheRoot, '/');
        }

        $env = getenv('SEED_MEDIA_CACHE');
        if (is_string($env) && $env !== '') {
            return rtrim($env, '/');
        }

        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            throw new \RuntimeException('No media cache root: set SEED_MEDIA_CACHE or HOME.');
        }

        return rtrim($home, '/') . '/.cache/siteation-seed';
    }

    /**
     * @param string $source
     * @return string file name that keeps the extension tar needs to pick a decompressor
     */
    private function archiveName(string $source): string
    {
        $path = (string) parse_url($source, PHP_URL_PATH);
        $name = basename($path);

        return $name !== '' ? $name : 'media.tar';
    }

    private function fetch(string $source, string $target): void
    {
        $scheme = strtolower((string) parse_url($source, PHP_URL_SCHEME));

        if ($scheme === 'http' || $scheme === 'https') {
            $this->download($source, $target);
            return;
        }

        $path = $scheme === 'file' ? (string) parse_url($source, PHP_URL_PATH) : $source;
        if (!str_starts_with($path, '/') || !is_file($path)) {
            throw new \RuntimeException(sprintf('Media archive %s not found.', $source));
        }
        if (!copy($path, $target)) {
            throw new \RuntimeException(sprintf('Could not copy media archive %s.', $source));
        }
    }

    private function download(string $url, string $target): void
    {
        $partial = $target . '.part';
        if ($this->githubRelease->handles($url)) {
            $this->githubRelease->download($url, $partial);
            rename($partial, $target);
            return;
        }

        $handle = fopen($partial, 'wb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Cannot write %s.', $partial));
        }

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FILE => $handle,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 30,
        ]);
        $ok = curl_exec($curl);
        $error = curl_error($curl);
        fclose($handle);

        if ($ok !== true) {
            unlink($partial);
            throw new \RuntimeException(sprintf('Downloading %s failed: %s', $url, $error));
        }

        rename($partial, $target);
    }

    /**
     * Extracts through the system tar, which picks gzip, zstd or zip from the file itself. Both GNU
     * tar and bsdtar refuse absolute and parent-climbing member paths by default. `-m` stamps files
     * with the extraction time: archives are packed with mtime 0, which would otherwise be served as
     * a 1970 Last-Modified and cached forever.
     *
     * @param string $archive
     * @param string $target
     */
    private function extract(string $archive, string $target): void
    {
        $partial = $target . '.part';
        if (is_dir($partial)) {
            $this->removeTree($partial);
        }
        $this->makeDir($partial);

        $process = new Process(['tar', '-xmf', $archive, '-C', $partial]);
        $process->setTimeout(null);
        $process->run();

        if (!$process->isSuccessful()) {
            $this->removeTree($partial);
            throw new \RuntimeException(sprintf(
                'Extracting %s failed: %s',
                $archive,
                trim($process->getErrorOutput())
            ));
        }

        rename($partial, $target);
    }

    private function makeDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Cannot create %s.', $dir));
        }
    }

    private function removeTree(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}

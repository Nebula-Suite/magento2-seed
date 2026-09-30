<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Media;

/**
 * Downloads a GitHub release asset through the API with the token in $GITHUB_TOKEN, so archives
 * attached to releases of a private repo can be fetched. Accepts the browser download url
 * (github.com/<owner>/<repo>/releases/download/<tag>/<name>) or the API asset url
 * (api.github.com/repos/<owner>/<repo>/releases/assets/<id>).
 */
class GithubRelease
{
    private const API = 'https://api.github.com';
    private const TOKEN_VARIABLE = 'GITHUB_TOKEN';
    private const MAX_RELEASE_PAGES = 10;

    /**
     * @param string $url
     * @return bool whether the url names a GitHub release asset
     */
    public function handles(string $url): bool
    {
        return $this->parse($url) !== null;
    }

    /**
     * Writes the asset behind a release url to a file.
     *
     * @param string $url browser download url or API asset url
     * @param string $target file to write
     * @throws \RuntimeException when the token is missing or cannot read the asset
     */
    public function download(string $url, string $target): void
    {
        $asset = $this->parse($url);
        if ($asset === null) {
            throw new \InvalidArgumentException(sprintf('%s is not a GitHub release asset url.', $url));
        }

        $repo = $asset['owner'] . '/' . $asset['repo'];
        $token = getenv(self::TOKEN_VARIABLE);
        if (!is_string($token) || trim($token) === '') {
            throw new \RuntimeException(sprintf(
                'Media archive %s is a GitHub release asset: set %s to a token that can read %s.',
                $url,
                self::TOKEN_VARIABLE,
                $repo
            ));
        }
        $token = trim($token);

        $apiUrl = $asset['id'] ?? $this->findAsset($repo, $asset['tag'], $asset['name'], $token, $url);
        [$status, $error] = $this->request($apiUrl, $token, 'application/octet-stream', $target);
        if ($status !== 200) {
            if (is_file($target)) {
                $error = $error !== '' ? $error : (string) file_get_contents($target, false, null, 0, 500);
                unlink($target);
            }
            throw $this->failure($url, $repo, $status, $error);
        }
    }

    /**
     * Finds the API url of an asset by release tag and file name. Lists releases rather than
     * looking the tag up, because the tag endpoint does not return draft releases.
     *
     * @param string $repo owner/repo
     * @param string $tag
     * @param string $name
     * @param string $token
     * @param string $url the url from media.json, for messages
     * @return string
     */
    private function findAsset(string $repo, string $tag, string $name, string $token, string $url): string
    {
        for ($page = 1; $page <= self::MAX_RELEASE_PAGES; $page++) {
            $listUrl = sprintf('%s/repos/%s/releases?per_page=100&page=%d', self::API, $repo, $page);
            [$status, $body] = $this->request($listUrl, $token, 'application/vnd.github+json');
            if ($status !== 200) {
                throw $this->failure($url, $repo, $status, $body);
            }

            $releases = json_decode($body, true);
            if (!is_array($releases) || $releases === []) {
                break;
            }
            foreach ($releases as $release) {
                if (($release['tag_name'] ?? null) !== $tag) {
                    continue;
                }
                foreach ((array) ($release['assets'] ?? []) as $asset) {
                    if (($asset['name'] ?? null) === $name && is_string($asset['url'] ?? null)) {
                        return $asset['url'];
                    }
                }
            }
        }

        throw new \RuntimeException(sprintf(
            'Media archive %s: no release %s with asset %s in %s that %s can see.',
            $url,
            $tag,
            $name,
            $repo,
            self::TOKEN_VARIABLE
        ));
    }

    /**
     * @param string $url
     * @param string $repo
     * @param int $status
     * @param string $detail
     * @return \RuntimeException
     */
    private function failure(string $url, string $repo, int $status, string $detail): \RuntimeException
    {
        if (in_array($status, [401, 403, 404], true)) {
            return new \RuntimeException(sprintf(
                'Media archive %s: %s cannot read %s (HTTP %d). Use a token with read access to its releases.',
                $url,
                self::TOKEN_VARIABLE,
                $repo,
                $status
            ));
        }

        return new \RuntimeException(sprintf(
            'Downloading media archive %s failed (HTTP %d): %s',
            $url,
            $status,
            $detail
        ));
    }

    /**
     * @param string $url
     * @return array{owner: string, repo: string, tag?: string, name?: string, id?: string}|null
     */
    private function parse(string $url): ?array
    {
        $part = '([A-Za-z0-9_.-]+)';
        if (preg_match('#^https://github\.com/' . $part . '/' . $part . '/releases/download/([^/]+)/([^/?\#]+)$#', $url, $m)) {
            return ['owner' => $m[1], 'repo' => $m[2], 'tag' => rawurldecode($m[3]), 'name' => rawurldecode($m[4])];
        }
        if (preg_match('#^https://api\.github\.com/repos/' . $part . '/' . $part . '/releases/assets/\d+$#', $url, $m)) {
            return ['owner' => $m[1], 'repo' => $m[2], 'id' => $url];
        }

        return null;
    }

    /**
     * Sends an authenticated GET. The asset endpoint redirects to storage on another host; curl
     * drops the Authorization header on that hop, which the storage signature requires.
     *
     * @param string $url
     * @param string $token
     * @param string $accept
     * @param string|null $file write the body here instead of returning it
     * @return array{0: int, 1: string} HTTP status (0 on a transport error) and the body or curl error
     */
    protected function request(string $url, string $token, string $accept, ?string $file = null): array
    {
        $handle = null;
        $curl = curl_init($url);
        $options = [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_USERAGENT => 'siteation-seed',
            CURLOPT_HTTPHEADER => [
                'Accept: ' . $accept,
                'Authorization: Bearer ' . $token,
                'X-GitHub-Api-Version: 2022-11-28',
            ],
        ];
        if ($file !== null) {
            $handle = fopen($file, 'wb');
            if ($handle === false) {
                throw new \RuntimeException(sprintf('Cannot write %s.', $file));
            }
            $options[CURLOPT_FILE] = $handle;
        } else {
            $options[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($curl, $options);

        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($handle !== null) {
            fclose($handle);
        }

        if ($body === false) {
            return [0, $error];
        }

        return [$status, is_string($body) ? $body : ''];
    }
}

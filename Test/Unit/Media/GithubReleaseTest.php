<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Media;

use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Media\GithubRelease;
use Siteation\Seed\Model\Media\MediaArchive;
use Siteation\Seed\Test\Unit\TempDir;

class GithubReleaseTest extends TestCase
{
    use TempDir {
        tearDown as removeTempDirs;
    }

    private const BROWSER_URL = 'https://github.com/Siteation/nebula-demos/releases/download/media-beauty-1/beauty-media.tar.gz';
    private const ASSET_URL = 'https://api.github.com/repos/Siteation/nebula-demos/releases/assets/42';
    private const TOKEN = 'ghp_secret-token-value';

    private string|false $previousToken;

    protected function setUp(): void
    {
        $this->previousToken = getenv('GITHUB_TOKEN');
        putenv('GITHUB_TOKEN=' . self::TOKEN);
    }

    protected function tearDown(): void
    {
        putenv($this->previousToken === false ? 'GITHUB_TOKEN' : 'GITHUB_TOKEN=' . $this->previousToken);
        $this->removeTempDirs();
    }

    public function testHandlesOnlyReleaseAssetUrls(): void
    {
        $release = new GithubRelease();

        self::assertTrue($release->handles(self::BROWSER_URL));
        self::assertTrue($release->handles(self::ASSET_URL));
        self::assertFalse($release->handles('https://example.com/beauty-media.tar.gz'));
        self::assertFalse($release->handles('https://github.com/Siteation/nebula-demos/archive/main.zip'));
    }

    public function testResolvesDraftReleaseAssetAndDownloadsItWithToken(): void
    {
        $release = $this->fake([
            [200, json_encode([
                ['tag_name' => 'other', 'assets' => [['name' => 'beauty-media.tar.gz', 'url' => 'wrong']]],
                ['tag_name' => 'media-beauty-1', 'draft' => true, 'assets' => [
                    ['name' => 'readme.txt', 'url' => 'wrong'],
                    ['name' => 'beauty-media.tar.gz', 'url' => self::ASSET_URL],
                ]],
            ])],
            [200, 'archive-bytes'],
        ]);
        $target = $this->tempDir() . '/media.tar.gz';

        $release->download(self::BROWSER_URL, $target);

        self::assertSame('archive-bytes', file_get_contents($target));
        self::assertSame(self::ASSET_URL, $release->calls[1]['url']);
        self::assertSame('application/octet-stream', $release->calls[1]['accept']);
        self::assertSame(self::TOKEN, $release->calls[1]['token']);
    }

    public function testAssetUrlSkipsTheReleaseLookup(): void
    {
        $release = $this->fake([[200, 'archive-bytes']]);

        $release->download(self::ASSET_URL, $this->tempDir() . '/media.tar.gz');

        self::assertCount(1, $release->calls);
    }

    public function testMissingTokenNamesTheVariable(): void
    {
        putenv('GITHUB_TOKEN');
        $release = $this->fake([]);

        try {
            $release->download(self::BROWSER_URL, $this->tempDir() . '/media.tar.gz');
            self::fail('A missing token must throw.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('set GITHUB_TOKEN', $e->getMessage());
            self::assertStringContainsString('Siteation/nebula-demos', $e->getMessage());
        }
        self::assertSame([], $release->calls);
    }

    public function testUnreadableRepoNamesTheVariableAndNeverTheToken(): void
    {
        $release = $this->fake([[404, '{"message":"Not Found"}']]);

        try {
            $release->download(self::BROWSER_URL, $this->tempDir() . '/media.tar.gz');
            self::fail('An unreadable repo must throw.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('GITHUB_TOKEN cannot read Siteation/nebula-demos', $e->getMessage());
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }
    }

    public function testMissingAssetIsNamed(): void
    {
        $release = $this->fake([[200, '[]']]);

        $this->expectExceptionMessage('no release media-beauty-1 with asset beauty-media.tar.gz');
        $release->download(self::BROWSER_URL, $this->tempDir() . '/media.tar.gz');
    }

    public function testFailedAssetDownloadLeavesNoFile(): void
    {
        $release = $this->fake([[403, 'denied']]);
        $target = $this->tempDir() . '/media.tar.gz';

        try {
            $release->download(self::ASSET_URL, $target);
            self::fail('A refused download must throw.');
        } catch (\RuntimeException) {
        }
        self::assertFileDoesNotExist($target);
    }

    public function testMediaArchiveVerifiesTheDownloadedChecksum(): void
    {
        $source = $this->tempDir();
        $this->writeFile($source . '/b/bp-001.webp', 'image');
        $archive = $this->tempDir() . '/beauty-media.tar.gz';
        exec(sprintf('tar -czf %s -C %s b', escapeshellarg($archive), escapeshellarg($source)));
        $release = $this->fake([[200, (string) file_get_contents($archive)]]);

        $files = (new MediaArchive($this->tempDir(), $release))
            ->ensure('beauty', self::ASSET_URL, (string) hash_file('sha256', $archive));

        self::assertSame('image', file_get_contents($files . '/b/bp-001.webp'));
    }

    /**
     * @param array<int, array{0: int, 1: string}> $responses
     * @return GithubRelease&object{calls: array<int, array{url: string, token: string, accept: string}>}
     */
    private function fake(array $responses): GithubRelease
    {
        return new class ($responses) extends GithubRelease {
            /** @var array<int, array{url: string, token: string, accept: string}> */
            public array $calls = [];

            /**
             * @param array<int, array{0: int, 1: string}> $responses
             */
            public function __construct(private array $responses)
            {
            }

            protected function request(string $url, string $token, string $accept, ?string $file = null): array
            {
                $this->calls[] = ['url' => $url, 'token' => $token, 'accept' => $accept];
                [$status, $body] = array_shift($this->responses) ?? [0, 'unexpected request'];
                if ($file === null) {
                    return [$status, $body];
                }
                file_put_contents($file, $body);

                return [$status, ''];
            }
        };
    }
}

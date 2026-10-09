<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Store;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Store\ValetEnvWriter;
use Siteation\Seed\Test\Unit\TempDir;

class ValetEnvWriterTest extends TestCase
{
    use TempDir;

    public function testBareHostIsNeverPinnedToAStoreView(): void
    {
        $root = $this->tempDir();
        touch($root . '/.valet-env.php');

        $this->writer($root, [['code' => 'track', 'value' => 'https://track.beauty.test/']])->rebuild();

        $map = include $root . '/.valet-env.php';
        $this->assertSame(['track.beauty'], array_keys($map));
        $this->assertSame('track', $map['track.beauty']['MAGE_RUN_CODE']);
    }

    public function testExistingEntriesAndCommentsSurviveTheRebuild(): void
    {
        $root = $this->tempDir();
        $this->writeFile($root . '/.valet-env.php', <<<'PHP'
<?php declare(strict_types=1);

// Local override, keep this.
return [
    'other.shop' => ['MAGE_RUN_CODE' => 'other', 'MAGE_RUN_TYPE' => 'store'],
];

PHP);

        $this->writer($root, [['code' => 'track', 'value' => 'https://track.beauty.test/']], ['other'])->rebuild();

        $written = (string) file_get_contents($root . '/.valet-env.php');
        $this->assertStringContainsString('// Local override, keep this.', $written);
        $this->assertStringContainsString("'other.shop' => ['MAGE_RUN_CODE' => 'other'", $written);
        $this->assertSame(['other.shop', 'track.beauty'], array_keys(include $root . '/.valet-env.php'));
    }

    public function testExistingEntryForTheSameSiteIsReplacedNotDuplicated(): void
    {
        $root = $this->tempDir();
        $this->writeFile($root . '/.valet-env.php', "<?php\nreturn [\n    'track.beauty' => ['MAGE_RUN_CODE' => 'old', 'MAGE_RUN_TYPE' => 'store'],\n];\n");

        $this->writer($root, [['code' => 'track', 'value' => 'https://track.beauty.test/']])->rebuild();

        $written = (string) file_get_contents($root . '/.valet-env.php');
        $this->assertSame(1, substr_count($written, "'track.beauty' =>"));
        $map = include $root . '/.valet-env.php';
        $this->assertSame('track', $map['track.beauty']['MAGE_RUN_CODE']);
    }

    public function testEntryForARemovedStoreViewIsPruned(): void
    {
        $root = $this->tempDir();
        $this->writeFile($root . '/.valet-env.php', <<<'PHP'
<?php
return [
    'track.beauty' => ['MAGE_RUN_CODE' => 'track', 'MAGE_RUN_TYPE' => 'store'],
    'other.shop' => ['MAGE_RUN_CODE' => 'other', 'MAGE_RUN_TYPE' => 'store'],
];
PHP);

        $this->writer($root, [], ['other'])->rebuild();

        $this->assertSame(['other.shop'], array_keys(include $root . '/.valet-env.php'));
    }

    public function testWebsiteAndCommentedEntriesSurvive(): void
    {
        $root = $this->tempDir();
        $this->writeFile($root . '/.valet-env.php', <<<'PHP'
<?php
return [
    'a.shop' => ['MAGE_RUN_CODE' => 'base', 'MAGE_RUN_TYPE' => 'website'],
    'b.shop' => ['MAGE_RUN_CODE' => 'gone', 'MAGE_RUN_TYPE' => 'website'],
    // 'c.shop' => ['MAGE_RUN_CODE' => 'gone', 'MAGE_RUN_TYPE' => 'store'],
];
PHP);

        $this->writer($root, [], [], ['base'])->rebuild();

        $written = (string) file_get_contents($root . '/.valet-env.php');
        $this->assertSame(['a.shop'], array_keys(include $root . '/.valet-env.php'));
        $this->assertStringContainsString("// 'c.shop'", $written);
    }

    public function testStaleBareHostPinToAnOwnedStoreCodeIsDropped(): void
    {
        $root = $this->tempDir();
        $this->writeFile($root . '/.valet-env.php', <<<'PHP'
<?php
return [
    'beauty' => ['MAGE_RUN_CODE' => 'track', 'MAGE_RUN_TYPE' => 'store'],
    'other.shop' => ['MAGE_RUN_CODE' => 'other', 'MAGE_RUN_TYPE' => 'store'],
];
PHP);

        $this->writer($root, [['code' => 'track', 'value' => 'https://track.beauty.test/']], ['other'], [], 'https://beauty.test/')->rebuild();

        $this->assertSame(['other.shop', 'track.beauty'], array_keys(include $root . '/.valet-env.php'));
    }

    public function testHandMadeBareHostPinToAnotherCodeSurvives(): void
    {
        $root = $this->tempDir();
        $this->writeFile($root . '/.valet-env.php', <<<'PHP'
<?php
return [
    'beauty' => ['MAGE_RUN_CODE' => 'base', 'MAGE_RUN_TYPE' => 'website'],
    'beauty.test2' => ['MAGE_RUN_CODE' => 'other', 'MAGE_RUN_TYPE' => 'store'],
];
PHP);

        $this->writer($root, [['code' => 'track', 'value' => 'https://track.beauty.test/']], ['other'], ['base'], 'https://beauty.test/')->rebuild();

        $map = include $root . '/.valet-env.php';
        $this->assertSame('base', $map['beauty']['MAGE_RUN_CODE']);
        $this->assertArrayHasKey('beauty.test2', $map);
    }

    public function testWithoutOptInNothingIsWritten(): void
    {
        $root = $this->tempDir();

        $this->writer($root, [])->rebuild();

        $this->assertFileDoesNotExist($root . '/.valet-env.php');
    }

    /**
     * @param array<int, array{code: string, value: string}> $storeRows store views with their own base URL
     * @param string[] $liveCodes codes of all existing store views, besides those in $storeRows
     * @param string[] $websiteCodes codes of all existing websites
     * @param string|null $defaultBaseUrl base URL at default scope
     */
    private function writer(
        string $root,
        array $storeRows,
        array $liveCodes = [],
        array $websiteCodes = [],
        ?string $defaultBaseUrl = null
    ): ValetEnvWriter
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createStub(Mysql::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quote')->willReturnArgument(0);
        $connection->method('fetchOne')->willReturn($defaultBaseUrl ?? false);
        $connection->method('fetchAll')->willReturn($storeRows);
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(
            array_merge($liveCodes, array_column($storeRows, 'code')),
            $websiteCodes
        );

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new ValetEnvWriter($resource, $root);
    }
}

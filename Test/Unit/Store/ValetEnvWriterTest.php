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

    /** @var string[] */
    private array $wheres = [];

    /** @var string[] */
    private array $joinedTables = [];

    public function testBareHostMapsToTheWebsiteDefaultViewNotViewOne(): void
    {
        $root = $this->tempDir();
        touch($root . '/.valet-env.php');

        $this->writer($root, 'https://beauty.test/', 'beauty')->rebuild();

        $this->assertStringContainsString("'beauty' => ['MAGE_RUN_CODE' => 'beauty'", (string) file_get_contents($root . '/.valet-env.php'));
        $this->assertContains('w.is_default = ?', $this->wheres);
        $this->assertContains('store_group', $this->joinedTables);
    }

    public function testWithoutOptInNothingIsWritten(): void
    {
        $root = $this->tempDir();

        $this->writer($root, 'https://beauty.test/', 'beauty')->rebuild();

        $this->assertFileDoesNotExist($root . '/.valet-env.php');
    }

    private function writer(string $root, string $baseUrl, string $defaultCode): ValetEnvWriter
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnCallback(function (array $table) use ($select): Select {
            $this->joinedTables[] = (string) reset($table);
            return $select;
        });
        $select->method('where')->willReturnCallback(function (string $cond) use ($select): Select {
            $this->wheres[] = $cond;
            return $select;
        });

        $connection = $this->createStub(Mysql::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quote')->willReturnArgument(0);
        // Order in rebuild(): default base URL, default view code.
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls($baseUrl, $defaultCode);
        $connection->method('fetchAll')->willReturn([]);

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new ValetEnvWriter($resource, $root);
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\ResidueCleaner;

class ResidueCleanerTest extends TestCase
{
    use TempDir;

    public function testPrunesEmptyCacheDirsAndKeepsFilledOnesAndTheRoot(): void
    {
        $media = $this->tempDir();
        $cache = $media . '/catalog/product/cache';
        mkdir($cache . '/abc/1/2', 0775, true);
        $this->writeFile($cache . '/def/a/b/kept.jpg', 'x');

        $this->cleaner($media)->removeEmptyImageCacheDirs();

        self::assertDirectoryExists($cache);
        self::assertDirectoryDoesNotExist($cache . '/abc');
        self::assertFileExists($cache . '/def/a/b/kept.jpg');
    }

    public function testDeletesStoreViewRows(): void
    {
        $deleted = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('delete')->willReturnCallback(function (string $table, array $where) use (&$deleted): int {
            $deleted[$table] = $where;
            return 1;
        });

        $this->cleaner($this->tempDir(), $connection)->removeStoreView(24);

        self::assertSame(['id = ?' => 24], $deleted['stores_data_exporter']);
        self::assertSame(['store_id = ?' => 24], $deleted['design_config_grid_flat']);
    }

    public function testStockRowsOfDeletedProductsOnly(): void
    {
        $deleted = [];
        $select = $this->createStub(\Magento\Framework\DB\Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(['5'], ['SKU-B']);
        $connection->method('delete')->willReturnCallback(function (string $table, array $where) use (&$deleted): int {
            $deleted[$table] = $where;
            return 1;
        });

        $this->cleaner($this->tempDir(), $connection)->removeProductStock(['SKU-A', 'SKU-B'], [4, 5]);

        self::assertSame(['product_id IN (?)' => [4]], $deleted['cataloginventory_stock_status']);
        self::assertSame(['sku IN (?)' => ['SKU-A']], $deleted['inventory_source_item']);
    }

    public function testKeepsStockRowsWhenTheStoredSkuDiffersOnlyInCase(): void
    {
        $deleted = [];
        $select = $this->createStub(\Magento\Framework\DB\Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturn(['sku-a']);
        $connection->method('delete')->willReturnCallback(function (string $table, array $where) use (&$deleted): int {
            $deleted[$table] = $where;
            return 1;
        });

        $this->cleaner($this->tempDir(), $connection)->removeProductStock(['SKU-A'], []);

        self::assertArrayNotHasKey('inventory_source_item', $deleted);
    }

    private function cleaner(string $mediaRoot, ?AdapterInterface $connection = null): ResidueCleaner
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection ?? $this->createStub(AdapterInterface::class));
        $resource->method('getTableName')->willReturnArgument(0);

        $directory = $this->createStub(WriteInterface::class);
        $directory->method('isDirectory')->willReturnCallback(fn (string $path): bool => is_dir($mediaRoot . '/' . $path));
        $directory->method('getAbsolutePath')->willReturnCallback(fn (string $path): string => $mediaRoot . '/' . $path);
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($directory);

        return new ResidueCleaner($resource, $filesystem);
    }
}

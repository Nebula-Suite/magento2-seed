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

    public function testReadsQuoteShipmentAndReservationReferencesOfTheGivenOrders(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->selectStub());
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [
                ['entity_id' => '1', 'quote_id' => '7', 'increment_id' => '000000001', 'stock_id' => '2'],
                ['entity_id' => '2', 'quote_id' => null, 'increment_id' => '000000002', 'stock_id' => null],
            ],
            [['order_id' => '1', 'sku' => 'A'], ['order_id' => '1', 'sku' => 'A'], ['order_id' => '2', 'sku' => 'B']]
        );
        $connection->method('fetchCol')->willReturn(['11', '12']);

        $references = $this->cleaner($this->tempDir(), $connection)->salesReferences([1, 2]);

        self::assertSame([7], $references['quotes']);
        self::assertSame([11, 12], $references['shipments']);
        self::assertSame([
            ['order_id' => 1, 'increment_id' => '000000001', 'skus' => ['A'], 'stock_ids' => [2]],
            ['order_id' => 2, 'increment_id' => '000000002', 'skus' => ['B'], 'stock_ids' => []],
        ], $references['reservations']);
    }

    public function testReservationOfAnotherStoreWithTheSameIncrementIdSurvives(): void
    {
        $rows = [
            'seed placed' => ['sku' => 'A', 'stock_id' => 2, 'object_id' => '', 'inc' => '000000001'],
            'seed shipped' => ['sku' => 'A', 'stock_id' => 2, 'object_id' => '5', 'inc' => '000000001'],
            'other store, other stock' => ['sku' => 'A', 'stock_id' => 3, 'object_id' => '', 'inc' => '000000001'],
            'other store, same stock, other sku' => ['sku' => 'Z', 'stock_id' => 2, 'object_id' => '', 'inc' => '000000001'],
            'other store shipped' => ['sku' => 'A', 'stock_id' => 3, 'object_id' => '9', 'inc' => '000000001'],
        ];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('delete')->willReturnCallback(function (string $table, array $where) use (&$rows): int {
            foreach ($rows as $name => $row) {
                $match = true;
                foreach ($where as $condition => $value) {
                    $actual = match (true) {
                        str_contains($condition, 'object_type') => 'order',
                        str_contains($condition, 'object_increment_id') => $row['inc'],
                        str_contains($condition, '$.object_id') => $row['object_id'],
                        str_starts_with($condition, 'sku') => $row['sku'],
                        str_starts_with($condition, 'stock_id') => $row['stock_id'],
                    };
                    $match = $match && (is_array($value) ? in_array($actual, $value, false) : $actual == $value);
                }
                if ($match) {
                    unset($rows[$name]);
                }
            }
            return 1;
        });

        $this->cleaner($this->tempDir(), $connection)->removeSalesResidue([], [
            'quotes' => [],
            'shipments' => [],
            'reservations' => [['order_id' => 5, 'increment_id' => '000000001', 'skus' => ['A'], 'stock_ids' => [2]]],
        ]);

        self::assertSame(
            ['other store, other stock', 'other store, same stock, other sku', 'other store shipped'],
            array_keys($rows)
        );
    }

    public function testSalesResidueIsKeyedToTheGivenOrdersOnly(): void
    {
        $deleted = [];
        $connection = $this->recordingConnection($deleted);

        $this->cleaner($this->tempDir(), $connection)->removeSalesResidue(
            [1, 2],
            ['quotes' => [7, 7], 'shipments' => [11], 'reservations' => []]
        );

        foreach (['sales_invoice_grid', 'sales_shipment_grid', 'sales_creditmemo_grid', 'sales_order_tax'] as $table) {
            self::assertSame(['order_id IN (?)' => [1, 2]], $deleted[$table], $table);
        }
        self::assertSame(['shipment_id IN (?)' => [11]], $deleted['inventory_shipment_source']);
        self::assertSame(['entity_id IN (?)' => [7]], $deleted['quote']);
        self::assertArrayNotHasKey('inventory_reservation', $deleted);
    }

    public function testNoReferencesMeansNoDeletes(): void
    {
        $deleted = [];
        $connection = $this->recordingConnection($deleted);

        $this->cleaner($this->tempDir(), $connection)
            ->removeSalesResidue([], ['quotes' => [], 'shipments' => [], 'reservations' => []]);

        self::assertSame([], $deleted);
    }

    public function testAggregatesOfDeletedProductsOnly(): void
    {
        $deleted = [];
        $select = $this->selectStub();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturn(['5']);
        $connection->method('fetchOne')->willReturn('1');
        $connection->method('delete')->willReturnCallback(function (string $table, array $where) use (&$deleted): int {
            $deleted[$table] = $where;
            return 1;
        });

        $this->cleaner($this->tempDir(), $connection)->removeProductAggregates([4, 5]);

        foreach (['daily', 'monthly', 'yearly'] as $period) {
            self::assertSame(['product_id IN (?)' => [4]], $deleted['sales_bestsellers_aggregated_' . $period]);
        }
        self::assertSame(
            ['entity_type = ?' => 1, 'entity_pk_value IN (?)' => [4]],
            $deleted['review_entity_summary']
        );
    }

    public function testAggregatesUntouchedWhenEveryProductSurvives(): void
    {
        $deleted = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->selectStub());
        $connection->method('fetchCol')->willReturn(['4']);
        $connection->method('delete')->willReturnCallback(function (string $table, array $where) use (&$deleted): int {
            $deleted[$table] = $where;
            return 1;
        });

        $this->cleaner($this->tempDir(), $connection)->removeProductAggregates([4]);

        self::assertSame([], $deleted);
    }

    private function selectStub(): \Magento\Framework\DB\Select
    {
        $select = $this->createStub(\Magento\Framework\DB\Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        return $select;
    }

    /** @param array<string, array<string, mixed>> $deleted */
    private function recordingConnection(array &$deleted): AdapterInterface
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('delete')->willReturnCallback(function (string $table, array $where) use (&$deleted): int {
            $deleted[$table] = $where;
            return 1;
        });

        return $connection;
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

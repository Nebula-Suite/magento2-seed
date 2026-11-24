<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Setup;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\ExpressionConverter;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Nebula\Seed\Setup\Patch\Data\MigrateFromSiteationSeed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MigrateFromSiteationSeedTest extends TestCase
{
    private const COLUMNS = ['entry_id' => [], 'entity_type' => [], 'entity_id' => [], 'natural_key' => []];

    public function testMergeDoesNotCopyOldEntryIdsAndDropsTheOldTable(): void
    {
        $insertColumns = null;
        $dropped = [];
        $connection = $this->connection(true, true);
        $connection->method('describeTable')->willReturn(self::COLUMNS);
        $connection->method('insertFromSelect')->willReturnCallback(
            function (Select $select, string $table, array $fields, int $mode) use (&$insertColumns): string {
                $insertColumns = $fields;
                self::assertSame(AdapterInterface::INSERT_IGNORE, $mode);
                return 'INSERT';
            }
        );
        $connection->method('dropTable')->willReturnCallback(
            function (string $table) use (&$dropped): AdapterInterface {
                $dropped[] = $table;
                return $this->createStub(AdapterInterface::class);
            }
        );

        $this->patch($connection)->apply();

        self::assertSame(['entity_type', 'entity_id', 'natural_key'], $insertColumns);
        self::assertSame(['siteation_seed_entity'], $dropped);
    }

    public function testRenamesWhenTheNewTableIsMissing(): void
    {
        $connection = $this->connection(true, false);
        $connection->expects(self::once())->method('renameTable')
            ->with('siteation_seed_entity', 'nebula_seed_entity');
        $connection->expects(self::never())->method('insertFromSelect');

        $this->patch($connection)->apply();
    }

    public function testDoesNothingToTrackingWhenTheOldTableIsGone(): void
    {
        $connection = $this->connection(false, true);
        $connection->expects(self::never())->method('renameTable');
        $connection->expects(self::never())->method('insertFromSelect');
        $connection->expects(self::never())->method('dropTable');

        $this->patch($connection)->apply();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function tablePrefixes(): array
    {
        return [
            'no prefix' => ['', 'nebula_seed_entity'],
            'short prefix' => ['p_', 'p_nebula_seed_entity'],
            'prefix pushing names past 64 characters' => [
                str_repeat('shop_with_a_long_table_prefix_', 2),
                str_repeat('shop_with_a_long_table_prefix_', 2) . 'nebula_seed_entity',
            ],
        ];
    }

    #[DataProvider('tablePrefixes')]
    public function testRenamedIndexesGetTheNamesTheResolverGives(string $prefix, string $new): void
    {
        $old = $prefix . 'siteation_seed_entity';
        $oldIndexes = [
            ['KEY_NAME' => 'PRIMARY', 'COLUMNS_LIST' => ['entry_id'], 'INDEX_TYPE' => 'primary'],
            $this->oldIndex($old, ['run_id'], 'index'),
            $this->oldIndex($old, ['profile', 'entity_type', 'natural_key'], 'unique'),
        ];
        $dropped = [];
        $added = [];
        $connection = $this->connection(true, false, $prefix, $oldIndexes);
        $connection->method('dropIndex')->willReturnCallback(
            function (string $table, string $name) use (&$dropped): AdapterInterface {
                $dropped[] = $name;
                return $this->createStub(AdapterInterface::class);
            }
        );
        $connection->method('addIndex')->willReturnCallback(
            function (string $table, string $name, array $columns, string $type) use (&$added): AdapterInterface {
                $added[$name] = $type;
                return $this->createStub(AdapterInterface::class);
            }
        );

        $this->patch($connection, $prefix)->apply();

        $expected = [
            $this->resolverName($new, ['run_id'], 'index') => 'index',
            $this->resolverName($new, ['profile', 'entity_type', 'natural_key'], 'unique') => 'unique',
        ];
        self::assertSame($expected, $added);
        self::assertSame(array_map(static fn (array $i): string => $i['KEY_NAME'], array_slice($oldIndexes, 1)), $dropped);
        foreach (array_keys($added) as $name) {
            self::assertLessThanOrEqual(64, strlen($name));
        }
    }

    public function testIndexesAlreadyNamedRightAreLeftAlone(): void
    {
        $connection = $this->connection(false, true, '', [
            $this->oldIndex('nebula_seed_entity', ['run_id'], 'index'),
        ]);
        $connection->expects(self::never())->method('dropIndex');
        $connection->expects(self::never())->method('addIndex');

        $this->patch($connection)->apply();
    }

    /**
     * @param string[] $columns
     * @return array<string, mixed>
     */
    private function oldIndex(string $table, array $columns, string $type): array
    {
        return [
            'KEY_NAME' => $this->resolverName($table, $columns, $type),
            'COLUMNS_LIST' => $columns,
            'INDEX_TYPE' => $type,
        ];
    }

    /**
     * @param string[] $columns
     */
    private function resolverName(string $table, array $columns, string $type): string
    {
        return strtoupper(ExpressionConverter::shortenEntityName(
            $table . '_' . implode('_', $columns),
            $type === 'unique' ? 'unq_' : 'idx_'
        ));
    }

    private function patch(AdapterInterface $connection, string $prefix = ''): MigrateFromSiteationSeed
    {
        $setup = $this->createStub(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnCallback(static fn (string $table): string => $prefix . $table);

        return new MigrateFromSiteationSeed($setup);
    }

    private function connection(bool $oldExists, bool $newExists, string $prefix = '', array $indexes = []): AdapterInterface
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('isTableExists')->willReturnCallback(
            static fn (string $table): bool => $table === $prefix . 'siteation_seed_entity' ? $oldExists : $newExists
        );
        $connection->method('select')->willReturn($select);
        $connection->method('getIndexList')->willReturn($indexes);
        $connection->method('getIndexName')->willReturnCallback(
            fn (string $table, array $columns, string $type): string => $this->resolverName($table, $columns, $type)
        );
        $connection->method('fetchCol')->willReturn([]);
        $connection->method('fetchAll')->willReturn([]);
        $connection->method('fetchOne')->willReturn(false);

        return $connection;
    }
}

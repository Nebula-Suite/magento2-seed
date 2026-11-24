<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Setup;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Nebula\Seed\Setup\Patch\Data\MigrateFromSiteationSeed;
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

    private function patch(AdapterInterface $connection): MigrateFromSiteationSeed
    {
        $setup = $this->createStub(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnArgument(0);

        return new MigrateFromSiteationSeed($setup);
    }

    private function connection(bool $oldExists, bool $newExists): AdapterInterface
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('isTableExists')->willReturnCallback(
            static fn (string $table): bool => $table === 'siteation_seed_entity' ? $oldExists : $newExists
        );
        $connection->method('select')->willReturn($select);
        $connection->method('getIndexList')->willReturn([]);
        $connection->method('fetchCol')->willReturn([]);
        $connection->method('fetchAll')->willReturn([]);
        $connection->method('fetchOne')->willReturn(false);

        return $connection;
    }
}

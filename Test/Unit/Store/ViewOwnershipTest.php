<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Store;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Store\ViewOwnership;
use Siteation\Seed\Model\Tracking\EntityTracker;

class ViewOwnershipTest extends TestCase
{
    public function testDeclaresViewsOfTheDefaultShapeOnly(): void
    {
        $views = [['code' => 'nl'], ['code' => 'de'], ['name' => 'no code']];

        self::assertSame(['nl', 'de'], ViewOwnership::declaredCodes(['default' => true, 'views' => $views]));
        self::assertSame([], ViewOwnership::declaredCodes(['view_code' => 'x', 'views' => $views]));
        self::assertSame([], ViewOwnership::declaredCodes(['default' => true]));
    }

    public function testForeignCodesAreExistingViewsThisProfileDidNotCreate(): void
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchPairs')->willReturn(['nl' => '20', 'de' => '21', 'pl' => '22']);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('findEntityId')->willReturnMap([
            ['sample', EntityTracker::TYPE_STORE_VIEW, 'nl', '20'],
            ['sample', EntityTracker::TYPE_STORE_VIEW, 'de', '99'],
            ['sample', EntityTracker::TYPE_STORE_VIEW, 'pl', null],
        ]);

        self::assertSame(['de', 'pl'], (new ViewOwnership($resource, $tracker))->foreignCodes('sample', ['nl', 'de', 'pl', 'fr']));
    }

    public function testChecksNothingWithoutViews(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');

        self::assertSame([], (new ViewOwnership($resource, $this->createStub(EntityTracker::class)))->foreignCodes('sample', []));
    }
}

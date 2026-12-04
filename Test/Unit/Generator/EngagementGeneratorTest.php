<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Compare\ItemFactory as CompareItemFactory;
use Magento\Catalog\Model\ResourceModel\Product\Compare\Item as CompareItemResource;
use Magento\Framework\App\ResourceConnection;
use Magento\ProductAlert\Model\PriceFactory;
use Magento\ProductAlert\Model\ResourceModel\Price as PriceAlertResource;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Wishlist\Model\Wishlist;
use Magento\Wishlist\Model\WishlistFactory;
use PHPUnit\Framework\TestCase;
use Nebula\Seed\Model\Generator\EngagementGenerator;
use Nebula\Seed\Model\Profile\Profile;
use Nebula\Seed\Model\Random\SeededRandom;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class EngagementGeneratorTest extends TestCase
{
    public function testRerunLeavesPopulatedWishlistUntouched(): void
    {
        $wishlist = $this->wishlist();
        $wishlist->expects(self::never())->method('addNewItem');
        $wishlist->expects(self::never())->method('save');

        $this->generate($wishlist, [11, 12]);
    }

    public function testFirstRunFillsEmptyWishlist(): void
    {
        $wishlist = $this->wishlist();
        $wishlist->expects(self::exactly(2))->method('addNewItem')->willReturn(new \stdClass());
        $wishlist->expects(self::once())->method('save');

        $this->generate($wishlist, []);
    }

    private function wishlist(): Wishlist
    {
        $wishlist = $this->createMock(Wishlist::class);
        $wishlist->method('loadByCustomerId')->willReturnSelf();
        $wishlist->method('getId')->willReturn(5);

        return $wishlist;
    }

    /**
     * @param int[] $existingProductIds Rows already in wishlist_item for the wishlist.
     */
    private function connection(array $existingProductIds): ResourceConnection
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $adapter->method('fetchCol')->willReturn(array_map('strval', $existingProductIds));

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);

        return $resource;
    }

    /**
     * @param int[] $existingProductIds
     */
    private function generate(Wishlist $wishlist, array $existingProductIds): void
    {
        $wishlistFactory = $this->createStub(WishlistFactory::class);
        $wishlistFactory->method('create')->willReturn($wishlist);

        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getById')->willReturn($this->createStub(Product::class));

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entriesOfType')->willReturnCallback(
            static fn (string $profile, string $type): array => [['entity_id' => '11'], ['entity_id' => '12']]
        );

        $generator = new EngagementGenerator(
            $wishlistFactory,
            $this->createStub(CompareItemFactory::class),
            $this->createStub(CompareItemResource::class),
            $this->createStub(PriceFactory::class),
            $this->createStub(PriceAlertResource::class),
            $productRepository,
            $this->connection($existingProductIds),
            $tracker
        );

        $profile = new Profile([
            'code' => 'beauty',
            'extras' => ['engagement' => [
                'wishlist_share' => 0.5,
                'wishlist_items' => 2,
                'compare_customers' => 0,
                'price_alerts' => 0,
            ]],
        ], '/srv/seed/beauty');
        $context = new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));

        $generator->generate($context, new NullOutput());
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Compare\ItemFactory as CompareItemFactory;
use Magento\Catalog\Model\ResourceModel\Product\Compare\Item as CompareItemResource;
use Magento\Framework\App\ResourceConnection;
use Magento\ProductAlert\Model\PriceFactory;
use Magento\ProductAlert\Model\ResourceModel\Price as PriceAlertResource;
use Magento\Wishlist\Model\ResourceModel\Item\Collection;
use Magento\Wishlist\Model\Wishlist;
use Magento\Wishlist\Model\WishlistFactory;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\EngagementGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class EngagementGeneratorTest extends TestCase
{
    public function testRerunLeavesPopulatedWishlistUntouched(): void
    {
        $wishlist = $this->wishlist(2);
        $wishlist->expects(self::never())->method('addNewItem');
        $wishlist->expects(self::never())->method('save');

        $this->generate($wishlist);
    }

    public function testFirstRunFillsEmptyWishlist(): void
    {
        $wishlist = $this->wishlist(0);
        $wishlist->expects(self::exactly(2))->method('addNewItem')->willReturn(new \stdClass());
        $wishlist->expects(self::once())->method('save');

        $this->generate($wishlist);
    }

    private function wishlist(int $itemCount): Wishlist
    {
        $items = $this->createStub(Collection::class);
        $items->method('getSize')->willReturn($itemCount);

        $wishlist = $this->createMock(Wishlist::class);
        $wishlist->method('loadByCustomerId')->willReturnSelf();
        $wishlist->method('getItemCollection')->willReturn($items);

        return $wishlist;
    }

    private function generate(Wishlist $wishlist): void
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
            $this->createStub(ResourceConnection::class),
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

<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\AbandonedCartGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\BufferedOutput;

class AbandonedCartGeneratorTest extends TestCase
{
    private int $savedCarts = 0;

    protected function setUp(): void
    {
        $this->savedCarts = 0;
    }

    public function testProductsAreForceReloadedPastTheRepositoryCache(): void
    {
        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects(self::atLeastOnce())
            ->method('get')
            ->with('SKU-1', false, null, true)
            ->willReturn($this->simpleProduct());

        $output = new BufferedOutput();
        $this->generator($productRepository, $this->createStub(Item::class))
            ->generate($this->context(), $output);

        self::assertSame(1, $this->savedCarts);
        self::assertStringContainsString('1 abandoned cart(s) created.', $output->fetch());
    }

    public function testAddReturningAMessageDoesNotCountAsAddedLine(): void
    {
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('get')->willReturn($this->simpleProduct());

        $output = new BufferedOutput();
        $this->generator($productRepository, 'Product that you are trying to add is not available.')
            ->generate($this->context(), $output);

        self::assertSame(0, $this->savedCarts);
        self::assertStringContainsString('0 abandoned cart(s) created.', $output->fetch());
    }

    /**
     * @return Product
     */
    private function simpleProduct(): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getTypeId')->willReturn('simple');

        return $product;
    }

    /**
     * @param ProductRepositoryInterface $productRepository
     * @param Item|string $addResult what Quote::addProduct returns for every line
     * @return AbandonedCartGenerator
     */
    private function generator(ProductRepositoryInterface $productRepository, Item|string $addResult): AbandonedCartGenerator
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('addProduct')->willReturn($addResult);

        $cartManagement = $this->createStub(CartManagementInterface::class);
        $cartManagement->method('createEmptyCartForCustomer')->willReturn(50);
        $cartRepository = $this->createStub(CartRepositoryInterface::class);
        $cartRepository->method('get')->willReturn($quote);
        $cartRepository->method('save')->willReturnCallback(function (): void {
            $this->savedCarts++;
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->createStub(AdapterInterface::class));
        $resource->method('getTableName')->willReturnArgument(0);

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entriesOfType')->willReturnCallback(
            static fn (string $profile, string $type): array => $type === EntityTracker::TYPE_CUSTOMER
                ? [['entity_id' => '7']]
                : [['entity_id' => '10', 'natural_key' => 'SKU-1']]
        );
        $tracker->method('findEntityId')->willReturn(null);

        return new AbandonedCartGenerator($cartManagement, $cartRepository, $productRepository, $resource, $tracker);
    }

    /**
     * @return RunContext
     */
    private function context(): RunContext
    {
        $context = new RunContext(
            'run-1',
            1,
            new Profile([
                'code' => 'track',
                'extras' => ['abandoned_carts' => ['count' => 1, 'items' => [1, 1]]],
            ], '/srv/seed/track'),
            '2026-01-01',
            new SeededRandom(1)
        );
        $context->setStore(new StoreContext(1, 1, 3, 2));

        return $context;
    }
}

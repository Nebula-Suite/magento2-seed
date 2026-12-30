<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Payment;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\Data\CreditmemoItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\InvoiceItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentTrackCreationInterfaceFactory;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\RefundOrderInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Nebula\Seed\Model\Generator\OrderGenerator;
use Nebula\Seed\Model\Profile\Profile;
use Nebula\Seed\Model\Random\SeededRandom;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Run\StoreContext;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\BufferedOutput;

class OrderGeneratorTest extends TestCase
{
    private const ADD_FAILURE = 'We don\'t have as many "Shirt" as you requested.';

    /** @var list<array<int, string>> lines on each quote at the moment it was saved */
    private array $savedLines = [];

    /** @var list<string> */
    private array $events = [];

    /** @var array<int, array{kind: string, message?: string}> add outcome per cart line, in order */
    private array $addOutcomes = [];

    private int $placedOrders = 0;

    /** @var list<array{table: string, values: array<string, string>}> */
    private array $updates = [];

    /** @var array<string, int[]> document ids the order has, by table */
    private array $documentIds = [];

    /** @var array<string, int> the one order, counted from 1, that has documents in a table */
    private array $onlyOnOrder = [];

    protected function setUp(): void
    {
        $this->updates = [];
        $this->documentIds = [];
        $this->onlyOnOrder = [];
        $this->savedLines = [];
        $this->events = [];
        $this->addOutcomes = [];
        $this->placedOrders = 0;
    }

    public function testFailedConfigurableChildAddLeavesNoOrphanParentLine(): void
    {
        $this->addOutcomes = [
            ['kind' => 'ok'],
            ['kind' => 'parent-then-throw', 'message' => self::ADD_FAILURE],
        ];

        $this->generator()->generate($this->context(1, [2, 2]), new BufferedOutput());

        self::assertSame([[1 => 'line-1']], $this->savedLines);
    }

    public function testFailedConfigurableAddReturningAnErrorStringLeavesNoOrphanParentLine(): void
    {
        $this->addOutcomes = [
            ['kind' => 'ok'],
            ['kind' => 'parent-then-error', 'message' => self::ADD_FAILURE],
        ];

        $this->generator()->generate($this->context(1, [2, 2]), new BufferedOutput());

        self::assertSame([[1 => 'line-1']], $this->savedLines);
    }

    public function testOrderWhereEveryLineFailsIsCountedWithItsReason(): void
    {
        $this->addOutcomes = [
            ['kind' => 'parent-then-throw', 'message' => self::ADD_FAILURE],
            ['kind' => 'parent-then-throw', 'message' => self::ADD_FAILURE],
        ];
        $output = new BufferedOutput();

        $this->generator()->generate($this->context(2, [1, 1]), $output);

        $text = $output->fetch();
        self::assertSame([], $this->savedLines);
        self::assertStringContainsString('0/2 orders created (none).', $text);
        self::assertStringContainsString('2 failed: ' . self::ADD_FAILURE . ' (2)', $text);
        self::assertStringContainsString('Order 1 not placed: ' . self::ADD_FAILURE, $text);
    }

    public function testSummaryReportsCreatedOverRequestedFailuresAndSkippedLines(): void
    {
        $this->addOutcomes = [
            ['kind' => 'ok'],
            ['kind' => 'parent-then-throw', 'message' => self::ADD_FAILURE],
            ['kind' => 'parent-then-error', 'message' => 'Out of stock'],
            ['kind' => 'parent-then-error', 'message' => 'Out of stock'],
        ];
        $output = new BufferedOutput();

        $this->generator()->generate($this->context(2, [2, 2]), $output);

        $text = $output->fetch();
        self::assertStringContainsString('1/2 orders created (pending 1).', $text);
        self::assertStringContainsString('1 failed: Out of stock (1)', $text);
        self::assertStringContainsString('3 lines skipped: Out of stock (2); ' . self::ADD_FAILURE . ' (1)', $text);
    }

    public function testSuccessfulRunPrintsNoFailureOrSkipLine(): void
    {
        $this->addOutcomes = [['kind' => 'ok'], ['kind' => 'ok']];
        $output = new BufferedOutput();

        $this->generator()->generate($this->context(2, [1, 1]), $output);

        $text = $output->fetch();
        self::assertStringContainsString('2/2 orders created (pending 2).', $text);
        self::assertStringNotContainsString('failed:', $text);
        self::assertStringNotContainsString('lines skipped:', $text);
    }

    public function testStockRegistryIsClearedBeforeTheFirstLineIsAdded(): void
    {
        $this->addOutcomes = [['kind' => 'ok']];

        $this->generator()->generate($this->context(1, [1, 1]), new BufferedOutput());

        self::assertSame(['stock-registry-clean', 'add'], array_slice($this->events, 0, 2));
    }

    public function testPerCustomerCountSupersedesCountAndIsDeterministic(): void
    {
        $this->addOutcomes = array_fill(0, 10, ['kind' => 'ok']);
        $first = new BufferedOutput();
        $this->generator()->generate($this->context(99, [1, 1], ['min' => 2, 'max' => 4]), $first);
        $placed = $this->placedOrders;

        self::assertGreaterThanOrEqual(2, $placed);
        self::assertLessThanOrEqual(4, $placed);
        self::assertStringContainsString(sprintf('%d/%d orders created', $placed, $placed), $first->fetch());

        $this->placedOrders = 0;
        $this->generator()->generate($this->context(99, [1, 1], ['min' => 2, 'max' => 4]), new BufferedOutput());
        self::assertSame($placed, $this->placedOrders);
    }

    public function testDocumentsAndGridsAreDatedAfterTheirOrder(): void
    {
        $this->addOutcomes = [['kind' => 'ok']];
        $this->documentIds = ['sales_invoice' => [3], 'sales_shipment' => [4]];

        $this->generator()->generate($this->context(1, [1, 1]), new BufferedOutput());

        $dates = array_column($this->updates, 'values', 'table');
        $ordered = $dates['sales_order']['created_at'];
        self::assertSame($ordered, $dates['sales_order_grid']['created_at']);
        foreach (['sales_invoice', 'sales_shipment'] as $table) {
            self::assertGreaterThan($ordered, $dates[$table]['created_at']);
            self::assertSame($dates[$table]['created_at'], $dates[$table . '_grid']['created_at']);
            self::assertSame($ordered, $dates[$table . '_grid']['order_created_at']);
        }
        self::assertSame($dates['sales_shipment']['created_at'], $dates['sales_shipment_track']['created_at']);
        self::assertSame($dates['sales_shipment']['created_at'], $dates['sales_order']['updated_at']);
        self::assertArrayNotHasKey('sales_creditmemo', $dates);
    }

    public function testTheFirstRefundedOrderIsDatedRecently(): void
    {
        $this->addOutcomes = [['kind' => 'ok'], ['kind' => 'ok']];
        $this->documentIds = ['sales_creditmemo' => [8]];

        $this->generator()->generate($this->context(2, [1, 1]), new BufferedOutput());

        $refunds = [];
        foreach ($this->updates as $update) {
            if ($update['table'] === 'sales_creditmemo') {
                $refunds[] = strtotime($update['values']['created_at']);
            }
        }
        self::assertEqualsWithDelta(time() - 129600, $refunds[0], 43300);
        self::assertLessThan(strtotime('2026-01-08'), $refunds[1]);
    }

    public function testEveryEighthPaidOrderIsDatedOnOneOfTheLastSevenDays(): void
    {
        $this->documentIds = ['sales_invoice' => [3]];
        $now = time();

        $this->generator()->generate($this->context(57, [1, 1]), new BufferedOutput());

        $dates = $this->orderDates();
        foreach (range(1, 7) as $day) {
            self::assertEqualsWithDelta($now - $day * 86400, $dates[($day - 1) * 8], 60);
        }
        self::assertCount(7, array_filter($dates, static fn (int $date): bool => $date > strtotime('2026-01-08')));
    }

    public function testRefundedOrdersAreNotDatedAsRecentSales(): void
    {
        $this->documentIds = ['sales_invoice' => [3], 'sales_creditmemo' => [8]];

        $this->onlyOnOrder = ['sales_creditmemo' => 1];
        $now = time();

        $this->generator()->generate($this->context(2, [1, 1]), new BufferedOutput());

        self::assertEqualsWithDelta($now - 86400, $this->orderDates()[1], 60);
    }

    /** @return list<int> */
    private function orderDates(): array
    {
        $dates = [];
        foreach ($this->updates as $update) {
            if ($update['table'] === 'sales_order') {
                $dates[] = strtotime($update['values']['created_at']);
            }
        }

        return $dates;
    }

    /**
     * @param int[] $itemsRange
     * @param array{min: int, max: int}|null $perCustomer
     */
    private function context(int $count, array $itemsRange, ?array $perCustomer = null): RunContext
    {
        $context = new RunContext(
            'run-1',
            1,
            new Profile([
                'code' => 'track',
                'orders' => [
                    'count' => $count,
                    'items_per_order' => $itemsRange,
                    'status_mix' => ['pending' => 1],
                ] + ($perCustomer === null ? [] : ['per_customer' => $perCustomer]),
            ], '/srv/seed/track'),
            '2026-01-01',
            new SeededRandom(1)
        );
        $context->setStore(new StoreContext(1, 1, 3, 2));

        return $context;
    }

    private function generator(): OrderGenerator
    {
        $collection = $this->createStub(Collection::class);
        foreach (['addAttributeToSelect', 'addFieldToFilter', 'addAttributeToFilter'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->method('getAllIds')->willReturn([10]);
        $productCollectionFactory = $this->createStub(CollectionFactory::class);
        $productCollectionFactory->method('create')->willReturn($collection);

        $product = $this->createStub(Product::class);
        $product->method('getTypeId')->willReturn('simple');
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getById')->willReturn($product);

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getAddresses')->willReturn([]);
        $customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $customerRepository->method('getById')->willReturn($customer);

        $quoteFactory = $this->createStub(QuoteFactory::class);
        $quoteFactory->method('create')->willReturnCallback(fn (): Quote => $this->quote());

        $cartRepository = $this->createStub(CartRepositoryInterface::class);
        $cartRepository->method('save')->willReturnCallback(function (Quote $quote): void {
            $lines = [];
            foreach ($quote->getItemsCollection()->getItems() as $id => $item) {
                $lines[$id] = $item->getName();
            }
            $this->savedLines[$this->placedOrders] = $lines;
        });

        $order = $this->createStub(Order::class);
        $order->method('getId')->willReturn(5);
        $order->method('getIncrementId')->willReturn('000000005');
        $order->method('getStatus')->willReturn('pending');
        $quoteManagement = $this->createStub(QuoteManagement::class);
        $quoteManagement->method('submit')->willReturnCallback(function () use ($order): Order {
            $this->placedOrders++;

            return $order;
        });
        $orderRepository = $this->createStub(OrderRepositoryInterface::class);
        $orderRepository->method('get')->willReturn($order);

        $connection = $this->createStub(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        $select->method('where')->willReturnSelf();
        $connection->method('select')->willReturn($select);
        $from = '';
        $select->method('from')->willReturnCallback(function (string $table) use (&$from, $select): Select {
            $from = $table;

            return $select;
        });
        $connection->method('fetchCol')->willReturnCallback(function () use (&$from): array {
            if (($this->onlyOnOrder[$from] ?? $this->placedOrders) !== $this->placedOrders) {
                return [];
            }

            return $this->documentIds[$from] ?? [];
        });
        $connection->method('update')->willReturnCallback(function (string $table, array $values): int {
            $this->updates[] = ['table' => $table, 'values' => $values];

            return 1;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entriesOfType')->willReturn([['entity_id' => '10']]);
        $tracker->method('entries')->willReturn([['entity_type' => EntityTracker::TYPE_CUSTOMER, 'entity_id' => '7']]);

        $stockRegistryStorage = $this->createStub(StockRegistryStorage::class);
        $stockRegistryStorage->method('clean')->willReturnCallback(function (): void {
            $this->events[] = 'stock-registry-clean';
        });

        return new OrderGenerator(
            $productCollectionFactory,
            $productRepository,
            $customerRepository,
            $quoteFactory,
            $cartRepository,
            $quoteManagement,
            $this->createStub(InvoiceOrderInterface::class),
            $this->createStub(ShipOrderInterface::class),
            $this->createStub(RefundOrderInterface::class),
            $resource,
            $storeManager,
            $this->createStub(DataObjectFactory::class),
            $this->createStub(IndexerRegistry::class),
            $tracker,
            $orderRepository,
            $this->createStub(OrderManagementInterface::class),
            $this->createStub(InvoiceItemCreationInterfaceFactory::class),
            $this->createStub(ShipmentItemCreationInterfaceFactory::class),
            $this->createStub(ShipmentTrackCreationInterfaceFactory::class),
            $this->createStub(CreditmemoItemCreationInterfaceFactory::class),
            $stockRegistryStorage
        );
    }

    /**
     * A quote whose addProduct plays the next scripted outcome. A configurable line adds its parent
     * first and only then fails on the child stock check, which is what Magento does.
     */
    private function quote(): Quote
    {
        /** @var array<int, Item> $items */
        $items = [];
        $nextId = 0;
        $collection = $this->createStub(\Magento\Quote\Model\ResourceModel\Quote\Item\Collection::class);
        $collection->method('getItems')->willReturnCallback(static function () use (&$items): array {
            return $items;
        });

        $quote = $this->createStub(Quote::class);
        $quote->method('getItemsCollection')->willReturn($collection);
        $quote->method('getBillingAddress')->willReturn($this->address());
        $quote->method('getShippingAddress')->willReturn($this->address());
        $quote->method('getPayment')->willReturn($this->createStub(Payment::class));
        $quote->method('addProduct')->willReturnCallback(
            function () use (&$items, &$nextId): Item|string {
                $this->events[] = 'add';
                $outcome = array_shift($this->addOutcomes) ?? ['kind' => 'ok'];
                if ($outcome['kind'] !== 'ok') {
                    $items[++$nextId] = $this->item('parent-' . $nextId);
                }
                if ($outcome['kind'] === 'parent-then-throw') {
                    throw new \RuntimeException($outcome['message']);
                }
                if ($outcome['kind'] === 'parent-then-error') {
                    return $outcome['message'];
                }
                $items[++$nextId] = $this->item('line-' . $nextId);

                return $items[$nextId];
            }
        );
        $quote->method('deleteItem')->willReturnCallback(
            function (Item $item) use (&$items, $quote): Quote {
                $items = array_filter($items, static fn (Item $existing): bool => $existing !== $item);

                return $quote;
            }
        );

        return $quote;
    }

    private function item(string $name): Item
    {
        $item = $this->createStub(Item::class);
        $item->method('getName')->willReturn($name);

        return $item;
    }

    /** An address that accepts any fluent setter, as the real one does through its magic methods. */
    private function address(): Address
    {
        return new class extends Address {
            public function __construct()
            {
            }

            public function __call($method, $args)
            {
                return $this;
            }

            public function addData(array $arr)
            {
                return $this;
            }

            public function collectShippingRates()
            {
                return $this;
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Generator;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Quote\Api\CartRepositoryInterface;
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
use Magento\Store\Model\StoreManagerInterface;
use Nebula\Seed\Model\Random\SeededRandom;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Sales\DocumentSchedule;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The "correct order" tier. Each order goes through the real quote -> submit service path (events,
 * indexers, stock, report rows), uses offline flatrate + check/money-order, then gets invoice /
 * shipment / credit-memo documents per a seeded status mix. created_at (order + grid) is rewritten to
 * a seeded historical date derived from the profile reference date, and the documents are dated after
 * it. Only a few refunded and a few paid orders are dated from the wall clock, so the dashboard has
 * recent refunds and recent revenue.
 * Capped count; each order is best-effort (a failure logs and is skipped, it does not abort the phase).
 */
class OrderGenerator implements GeneratorInterface
{
    /** Every so many refunded orders, starting with the first, is a recent one. */
    private const RECENT_REFUND_EVERY = 8;

    /** Every so many paid orders without a refund, starting with the first, is a recent one. */
    private const RECENT_SALE_EVERY = 8;

    /** One recent sale for each day the dashboard's Today tab covers. */
    private const RECENT_SALE_DAYS = 7;

    public function __construct(
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly QuoteFactory $quoteFactory,
        private readonly CartRepositoryInterface $cartRepository,
        private readonly QuoteManagement $quoteManagement,
        private readonly InvoiceOrderInterface $invoiceOrder,
        private readonly ShipOrderInterface $shipOrder,
        private readonly RefundOrderInterface $refundOrder,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly DataObjectFactory $dataObjectFactory,
        private readonly IndexerRegistry $indexerRegistry,
        private readonly EntityTracker $tracker,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderManagementInterface $orderManagement,
        private readonly InvoiceItemCreationInterfaceFactory $invoiceItemFactory,
        private readonly ShipmentItemCreationInterfaceFactory $shipmentItemFactory,
        private readonly ShipmentTrackCreationInterfaceFactory $trackFactory,
        private readonly CreditmemoItemCreationInterfaceFactory $creditmemoItemFactory,
        private readonly StockRegistryStorage $stockRegistryStorage
    ) {
    }

    /**
     * Parcel carriers used for shipment tracking numbers, by shipping country. carrier_code "custom"
     * keeps Magento from trying to reach a real carrier API for a status lookup.
     *
     * @var array<string, array<int, array{title:string, prefix:string}>>
     */
    private const CARRIERS = [
        'NL' => [
            ['title' => 'PostNL', 'prefix' => '3STBJG'],
            ['title' => 'DHL Parcel', 'prefix' => 'JVGL0'],
            ['title' => 'DPD', 'prefix' => '05490'],
            ['title' => 'GLS', 'prefix' => 'ZX'],
        ],
        'US' => [
            ['title' => 'UPS', 'prefix' => '1Z9R5W'],
            ['title' => 'FedEx', 'prefix' => '7749'],
            ['title' => 'USPS', 'prefix' => '9400111'],
        ],
        'IE' => [
            ['title' => 'An Post', 'prefix' => 'CE'],
            ['title' => 'DPD Ireland', 'prefix' => '15501'],
            ['title' => 'Fastway', 'prefix' => 'FW'],
        ],
    ];

    public function label(): string
    {
        return 'orders';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = $context->profile->get('orders', []);
        $perCustomer = (array) ($config['per_customer'] ?? []);
        $count = $perCustomer === [] ? (int) ($config['count'] ?? 0) : 0;
        if ($count < 1 && $perCustomer === []) {
            $output->writeln('  <comment>No order config; skipping orders.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();

        // Orders have no natural key, so they cannot be deduped on re-run. Skip if this profile
        // already has orders; use --fresh (or clean) to regenerate.
        if ($this->profileHasOrders($profileCode)) {
            $output->writeln('  <comment>Orders already exist for this profile; use --fresh to regenerate.</comment>');
            return;
        }

        // Products created earlier this run are not yet in the inventory index (orders place before
        // the post-generate reindex), so they read as not-salable and addProduct rejects them. Build
        // the salability index now — this is effective within the same process.
        $this->reindexSalability();

        $productIds = $this->orderableProductIds($profileCode);
        $customerIds = $this->trackedCustomerIds($profileCode);
        if ($productIds === [] || $customerIds === []) {
            $output->writeln('  <comment>No orderable products or customers; skipping orders.</comment>');
            return;
        }

        $itemsRange = $config['items_per_order'] ?? [1, 3];
        $statusMix = (array) ($config['status_mix'] ?? ['processing' => 3, 'complete' => 4, 'pending' => 1, 'closed' => 1]);
        $spreadDays = (int) ($config['date_spread_days'] ?? 365);
        $referenceTs = strtotime($context->referenceDate) ?: strtotime('2026-01-01');

        $random = $context->sub('orders');
        $dateRandom = $context->sub('orders.document_dates');
        $now = time();
        $refunded = 0;
        $paid = 0;
        $plan = [];
        if ($perCustomer !== []) {
            $planRandom = $context->sub('orders.per_customer');
            foreach ($customerIds as $customerId) {
                for ($n = $planRandom->range((int) $perCustomer['min'], (int) $perCustomer['max']); $n > 0; $n--) {
                    $plan[] = $customerId;
                }
            }
            $count = count($plan);
        }
        $created = 0;
        $failures = [];
        $lineSkips = [];
        $documents = [];
        $paymentMethods = (array) ($config['payment_methods'] ?? ['checkmo']);

        for ($i = 1; $i <= $count; $i++) {
            $status = $this->weightedPick($statusMix, $random);

            try {
                $order = $this->placeOrder(
                    $context,
                    $productIds,
                    $plan === [] ? $customerIds : [$plan[$i - 1]],
                    $itemsRange,
                    $paymentMethods[$random->range(0, count($paymentMethods) - 1)],
                    $random,
                    $orderLineSkips
                );
            } catch (\Throwable $e) {
                $failures[] = $e->getMessage();
                $output->writeln(sprintf('  <comment>Order %d not placed: %s</comment>', $i, $e->getMessage()));
                continue;
            } finally {
                array_push($lineSkips, ...($orderLineSkips ?? []));
            }
            if ($order === null) {
                $reason = $orderLineSkips === [] ? 'no line could be added' : implode('; ', array_unique($orderLineSkips));
                $failures[] = $reason;
                $output->writeln(sprintf('  <comment>Order %d not placed: %s</comment>', $i, $reason));
                continue;
            }

            // Track the order BEFORE adding documents, so a document failure never orphans a placed
            // order (teardown must still be able to remove it).
            $this->tracker->record(
                $context->runId,
                $profileCode,
                EntityTracker::TYPE_ORDER,
                (string) $order->getId(),
                (string) $order->getIncrementId()
            );
            $created++;

            try {
                $this->applyStatus((int) $order->getId(), $status, $random);
                $orderId = (int) $order->getId();
                $hasRefund = $this->documentIds('sales_creditmemo', $orderId) !== [];
                $recentRefund = $hasRefund && $refunded++ % self::RECENT_REFUND_EVERY === 0;
                $offset = $random->range(0, max(1, $spreadDays)) * 86400 + $random->range(0, 86399);
                $orderTs = $referenceTs - $offset;
                if (!$hasRefund && $this->documentIds('sales_invoice', $orderId) !== []) {
                    $orderTs = $this->recentSaleTs($paid++, $now) ?? $orderTs;
                }
                $this->backdate($orderId, DocumentSchedule::plan($orderTs, $now, $recentRefund, $dateRandom));
            } catch (\Throwable $e) {
                $output->writeln(sprintf('  <comment>Order %d documents incomplete: %s</comment>', $i, $e->getMessage()));
            }

            // Record the state the order actually reached. A partial recipe on an unsplittable order
            // lands on the full state, and a document failure leaves it earlier still — counting the
            // requested status would quietly overstate the coverage.
            $reached = (string) $this->orderRepository->get((int) $order->getId())->getStatus();
            $documents[$reached] = ($documents[$reached] ?? 0) + 1;
        }

        ksort($documents);
        $summary = [];

        foreach ($documents as $reached => $number) {
            $summary[] = sprintf('%s %d', $reached, $number);
        }

        $output->writeln(sprintf(
            '  <info>%d/%d orders created (%s).</info>',
            $created,
            $count,
            $summary === [] ? 'none' : implode(', ', $summary)
        ));

        if ($failures !== []) {
            $output->writeln(sprintf(
                '  <comment>%d failed: %s</comment>',
                count($failures),
                $this->tally($failures)
            ));
        }

        if ($lineSkips !== []) {
            $output->writeln(sprintf(
                '  <comment>%d lines skipped: %s</comment>',
                count($lineSkips),
                $this->tally($lineSkips)
            ));
        }
    }

    /**
     * @param int $paid how many paid orders without a refund came before this one
     * @param int $now
     * @return int|null a date one to seven whole days before now, or null to keep the profile date
     */
    private function recentSaleTs(int $paid, int $now): ?int
    {
        $day = intdiv($paid, self::RECENT_SALE_EVERY) + 1;

        return $paid % self::RECENT_SALE_EVERY === 0 && $day <= self::RECENT_SALE_DAYS
            ? $now - $day * 86400
            : null;
    }

    /**
     * @param int[] $productIds
     * @param int[] $customerIds
     * @param array<int,int> $itemsRange
     * @param string[] $lineSkips filled with one reason per cart line that could not be added
     */
    private function placeOrder(
        RunContext $context,
        array $productIds,
        array $customerIds,
        array $itemsRange,
        string $paymentMethod,
        SeededRandom $random,
        ?array &$lineSkips = null
    ): ?Order {
        $lineSkips = [];
        $storeCtx = $context->getStore();
        $store = $storeCtx !== null
            ? $this->storeManager->getStore($storeCtx->storeViewId)
            : $this->storeManager->getStore();
        $customerId = $customerIds[$random->range(0, count($customerIds) - 1)];
        $customer = $this->customerRepository->getById($customerId);

        $quote = $this->quoteFactory->create();
        $quote->setStoreId($store->getId());
        $quote->setCurrency();
        $quote->assignCustomer($customer);

        $lineCount = $random->range((int) ($itemsRange[0] ?? 1), (int) ($itemsRange[1] ?? 3));
        $added = 0;
        for ($l = 0; $l < $lineCount; $l++) {
            $productId = $productIds[$random->range(0, count($productIds) - 1)];
            $itemsBefore = $quote->getItemsCollection()->getItems();
            try {
                // Force-reload: the catalog phase cached these instances pre-index (is_salable=false);
                // the repository's per-request cache would otherwise hand back the stale, unsalable one.
                $product = $this->productRepository->getById($productId, false, null, true);
                $qty = $random->range(1, 3);
                $request = $product->getTypeId() === 'configurable'
                    ? $this->buildBuyRequest($product, $qty, $random)
                    : $qty;
                if ($request === null) {
                    $lineSkips[] = 'configurable has no salable child';
                    continue;
                }
                $result = $quote->addProduct($product, $request);
                if (is_string($result)) {
                    $lineSkips[] = (string) $result;
                    $this->discardNewItems($quote, $itemsBefore);
                    continue; // addProduct returns an error string rather than throwing
                }
                $added++;
            } catch (\Throwable $e) {
                $lineSkips[] = $e->getMessage();
                $this->discardNewItems($quote, $itemsBefore);
            }
        }
        if ($added === 0) {
            return null;
        }

        $addressData = $this->addressData($customer);
        $quote->getBillingAddress()->addData($addressData);
        $shipping = $quote->getShippingAddress();
        $shipping->addData($addressData);
        $shipping->setCollectShippingRates(true)
            ->collectShippingRates()
            ->setShippingMethod('flatrate_flatrate');

        // Persist the quote before wiring payment, then submit. The payment needs its quote link set
        // (otherwise getMethodInstance() dereferences a null quote).
        $quote->setInventoryProcessed(false);
        $quote->collectTotals();
        $this->cartRepository->save($quote);

        $paymentData = ['method' => $paymentMethod];

        // Purchase order will not validate without a reference number.
        if ($paymentMethod === 'purchaseorder') {
            $paymentData['po_number'] = sprintf('PO-%06d', $random->range(1, 999999));
        }

        $payment = $quote->getPayment();
        $payment->setQuote($quote);
        $payment->importData($paymentData);
        $this->cartRepository->save($quote);

        /** @var Order $order */
        $order = $this->quoteManagement->submit($quote);

        return $order;
    }

    /**
     * Drive one order into the requested state.
     *
     * High-level order-service APIs are used throughout because they run the OrderStateResolver, so
     * state/status update correctly (the low-level InvoiceService + Transaction path leaves the order
     * in state "new" and needs an is_in_process flag to compensate).
     *
     * The partial variants need something to split. When an order has a single line of a single unit
     * there is nothing to halve, so it lands on the corresponding full state instead — the caller
     * records the state the order actually reached, not the one requested.
     */
    private function applyStatus(int $orderId, string $status, SeededRandom $random): void
    {
        switch ($status) {
            case 'pending':
                return;

            case 'canceled':
                $this->orderManagement->cancel($orderId);
                return;

            case 'holded':
                $this->orderManagement->hold($orderId);
                return;

            case 'payment_review':
                // No offline payment method reaches this state on its own; set it directly so the
                // grids and any review workflow have a row to work with.
                $order = $this->orderRepository->get($orderId);
                $order->setState(Order::STATE_PAYMENT_REVIEW)->setStatus(Order::STATE_PAYMENT_REVIEW);
                $this->orderRepository->save($order);
                return;

            case 'partially_invoiced':
                $this->invoiceOrder->execute($orderId, false, $this->halfInvoiceItems($orderId));
                return;
        }

        // Everything below is invoiced in full first (offline capture).
        $this->invoiceOrder->execute($orderId, false);

        switch ($status) {
            case 'partially_shipped':
                $this->shipOrder->execute(
                    $orderId,
                    $this->halfShipmentItems($orderId),
                    false,
                    false,
                    null,
                    $this->buildTracks($orderId, $random)
                );
                return;

            case 'complete':
                $this->shipOrder->execute($orderId, [], false, false, null, $this->buildTracks($orderId, $random));
                return;

            case 'partially_refunded':
                $this->shipOrder->execute($orderId, [], false, false, null, $this->buildTracks($orderId, $random));
                $this->refundOrder->execute($orderId, $this->halfCreditmemoItems($orderId));
                return;

            case 'closed':
                $this->refundOrder->execute($orderId); // full offline credit memo -> state closed
                return;
        }
    }

    /**
     * Half the ordered quantity of each line, dropping the last line entirely when there is more than
     * one, so the invoice is unambiguously partial.
     *
     * @return \Magento\Sales\Api\Data\InvoiceItemCreationInterface[] empty ⇒ invoice everything
     */
    private function halfInvoiceItems(int $orderId): array
    {
        $items = [];

        foreach ($this->splittableLines($orderId) as $orderItemId => $qty) {
            $item = $this->invoiceItemFactory->create();
            $item->setOrderItemId($orderItemId);
            $item->setQty($qty);
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @return \Magento\Sales\Api\Data\ShipmentItemCreationInterface[] empty ⇒ ship everything
     */
    private function halfShipmentItems(int $orderId): array
    {
        $items = [];

        foreach ($this->splittableLines($orderId) as $orderItemId => $qty) {
            $item = $this->shipmentItemFactory->create();
            $item->setOrderItemId($orderItemId);
            $item->setQty($qty);
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @return \Magento\Sales\Api\Data\CreditmemoItemCreationInterface[] empty ⇒ refund everything
     */
    private function halfCreditmemoItems(int $orderId): array
    {
        $items = [];

        foreach ($this->splittableLines($orderId) as $orderItemId => $qty) {
            $item = $this->creditmemoItemFactory->create();
            $item->setOrderItemId($orderItemId);
            $item->setQty($qty);
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Work out a strict subset of the order's lines.
     *
     * @return array<int, float> order item id => qty, empty when the order cannot be split
     */
    private function splittableLines(int $orderId): array
    {
        $order = $this->orderRepository->get($orderId);
        $lines = [];

        foreach ($order->getAllItems() as $item) {
            if ($item->getParentItem()) {
                continue; // configurable children follow their parent
            }

            $lines[(int) $item->getItemId()] = (float) $item->getQtyOrdered();
        }

        if ($lines === []) {
            return [];
        }

        // More than one line: keep all but the last, halving quantities where possible.
        if (count($lines) > 1) {
            array_pop($lines);

            return array_map(static fn (float $qty): float => max(1.0, floor($qty / 2)) , $lines);
        }

        // Single line: only splittable when it carries more than one unit.
        $qty = reset($lines);

        if ($qty < 2) {
            return [];
        }

        return [array_key_first($lines) => floor($qty / 2)];
    }

    /**
     * @return \Magento\Sales\Api\Data\ShipmentTrackCreationInterface[]
     */
    private function buildTracks(int $orderId, SeededRandom $random): array
    {
        $country = (string) $this->orderRepository->get($orderId)->getShippingAddress()?->getCountryId();
        $carriers = self::CARRIERS[$country] ?? self::CARRIERS['NL'];
        $carrier = $carriers[$random->range(0, count($carriers) - 1)];

        $track = $this->trackFactory->create();
        $track->setCarrierCode('custom');
        $track->setTitle($carrier['title']);
        $track->setTrackNumber(
            $carrier['prefix'] . str_pad((string) $random->range(1, 99999999), 9, '0', STR_PAD_LEFT)
        );

        return [$track];
    }

    /**
     * Rewrite the dates of the order, its documents and their grids via SQL only. We deliberately do
     * NOT save the order model here: the in-memory instance is stale after the document APIs ran, and
     * saving it would revert the freshly-resolved state/status.
     */
    private function backdate(int $orderId, DocumentSchedule $schedule): void
    {
        $orderDate = date('Y-m-d H:i:s', $schedule->order);
        $lastDate = $orderDate;
        $documents = [
            'sales_invoice' => $schedule->invoice,
            'sales_shipment' => $schedule->shipment,
            'sales_creditmemo' => $schedule->creditmemo,
        ];

        foreach ($documents as $table => $timestamp) {
            $ids = $this->documentIds($table, $orderId);
            if ($ids === []) {
                continue;
            }
            $date = date('Y-m-d H:i:s', $timestamp);
            $lastDate = max($lastDate, $date);
            $dates = ['created_at' => $date, 'updated_at' => $date];
            $this->updateTable($table, $dates, ['entity_id IN (?)' => $ids]);
            $this->updateTable(
                $table . '_grid',
                $dates + ['order_created_at' => $orderDate],
                ['entity_id IN (?)' => $ids]
            );
            if ($table === 'sales_shipment') {
                $this->updateTable('sales_shipment_track', $dates, ['parent_id IN (?)' => $ids]);
            }
        }

        foreach (['sales_order', 'sales_order_grid'] as $table) {
            $this->updateTable(
                $table,
                ['created_at' => $orderDate, 'updated_at' => $lastDate],
                ['entity_id = ?' => $orderId]
            );
        }
    }

    /** @return int[] */
    private function documentIds(string $table, int $orderId): array
    {
        $connection = $this->resource->getConnection();

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName($table), ['entity_id'])
                ->where('order_id = ?', $orderId)
        ));
    }

    /**
     * @param array<string, string> $values
     * @param array<string, mixed> $where
     */
    private function updateTable(string $table, array $values, array $where): void
    {
        $this->resource->getConnection()->update($this->resource->getTableName($table), $values, $where);
    }

    /**
     * The profile's purchasable top level products: tracked (so a declared catalog with its own SKUs
     * counts too), enabled, visible, and in stock. A configurable reads as out of stock when none of
     * its children can be bought, so it drops out here instead of failing every add to cart.
     *
     * @return int[]
     */
    private function orderableProductIds(string $profileCode): array
    {
        $tracked = array_filter(array_map(
            'intval',
            array_column($this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_PRODUCT), 'entity_id')
        ));
        if ($tracked === []) {
            return [];
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect('visibility')
            ->addFieldToFilter('entity_id', ['in' => array_values($tracked)])
            ->addFieldToFilter('type_id', ['in' => ['simple', 'configurable']])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        $ids = array_map('intval', $collection->getAllIds());
        if ($ids === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $inStock = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName('cataloginventory_stock_status'), ['product_id'])
                ->where('product_id IN (?)', $ids)
                ->where('stock_status = ?', 1)
        ));
        sort($inStock);

        // An install without the legacy stock index has no rows here; addProduct still refuses
        // unsalable products one by one.
        return $inStock !== [] ? $inStock : $ids;
    }

    /**
     * Build a configurable buy request from one seeded salable child, so the chosen option values
     * always exist as a product (an imported catalog need not carry the full cartesian).
     */
    private function buildBuyRequest($product, int $qty, SeededRandom $random): ?\Magento\Framework\DataObject
    {
        /** @var \Magento\ConfigurableProduct\Model\Product\Type\Configurable $type */
        $type = $product->getTypeInstance();
        $children = array_values($type->getSalableUsedProducts($product));
        if ($children === []) {
            return null;
        }
        usort($children, static fn ($a, $b): int => (int) $a->getId() <=> (int) $b->getId());
        $child = $children[$random->range(0, count($children) - 1)];

        $superAttribute = [];
        foreach ($type->getConfigurableAttributes($product) as $attribute) {
            $code = (string) $attribute->getProductAttribute()->getAttributeCode();
            $value = $child->getData($code)
                ?? $child->getResource()->getAttributeRawValue((int) $child->getId(), $code, (int) $product->getStoreId());
            $superAttribute[(int) $attribute->getAttributeId()] = (int) $value;
        }

        return $this->dataObjectFactory->create(['data' => [
            'qty' => $qty,
            'super_attribute' => $superAttribute,
        ]]);
    }

    /**
     * Drop the lines a failed addProduct left behind. A configurable adds its parent line first and
     * the stock check on the child can throw afterwards, which would otherwise leave a parent without
     * its child row in the order.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param \Magento\Quote\Model\Quote\Item[] $itemsBefore the quote lines present before the add
     */
    private function discardNewItems($quote, array $itemsBefore): void
    {
        foreach ($quote->getItemsCollection()->getItems() as $item) {
            if (!in_array($item, $itemsBefore, true)) {
                $quote->deleteItem($item);
            }
        }
    }

    /**
     * @param string[] $reasons
     */
    private function tally(array $reasons): string
    {
        $counts = array_count_values($reasons);
        arsort($counts);
        $parts = [];

        foreach ($counts as $reason => $number) {
            $parts[] = sprintf('%s (%d)', $reason, $number);
        }

        return implode('; ', $parts);
    }

    private function reindexSalability(): void
    {
        foreach (['cataloginventory_stock', 'inventory'] as $indexerId) {
            try {
                $this->indexerRegistry->get($indexerId)->reindexAll();
            } catch (\Throwable) {
                // indexer not present (e.g. MSI disabled) — ignore
            }
        }

        // The catalog phase read these products' stock items before they were saved, so the registry
        // still holds empty ones and the child stock check of every configurable line would throw.
        $this->stockRegistryStorage->clean();
    }

    private function profileHasOrders(string $profileCode): bool
    {
        foreach ($this->tracker->entries($profileCode, null) as $entry) {
            if ($entry['entity_type'] === EntityTracker::TYPE_ORDER) {
                return true;
            }
        }

        return false;
    }

    /** @return int[] */
    private function trackedCustomerIds(string $profileCode): array
    {
        $ids = [];
        foreach ($this->tracker->entries($profileCode, null) as $entry) {
            if ($entry['entity_type'] === EntityTracker::TYPE_CUSTOMER) {
                $ids[] = (int) $entry['entity_id'];
            }
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private function addressData(\Magento\Customer\Api\Data\CustomerInterface $customer): array
    {
        $addresses = $customer->getAddresses() ?? [];
        $address = $addresses[0] ?? null;

        $data = [
            'firstname' => $customer->getFirstname(),
            'lastname' => $customer->getLastname(),
            'email' => $customer->getEmail(),
            'telephone' => '0600000000',
            'street' => ['Sample Street 1'],
            'city' => 'Amsterdam',
            'postcode' => '1011 AA',
            'country_id' => 'NL',
        ];

        if ($address !== null) {
            $data['firstname'] = $address->getFirstname() ?: $data['firstname'];
            $data['lastname'] = $address->getLastname() ?: $data['lastname'];
            $data['telephone'] = $address->getTelephone() ?: $data['telephone'];
            $data['street'] = $address->getStreet() ?: $data['street'];
            $data['city'] = $address->getCity() ?: $data['city'];
            $data['postcode'] = $address->getPostcode() ?: $data['postcode'];
            $data['country_id'] = $address->getCountryId() ?: $data['country_id'];
            if ($address->getRegion() !== null) {
                $data['region'] = $address->getRegion()->getRegion();
                $data['region_id'] = $address->getRegionId();
            }
        }

        return $data;
    }

    /**
     * @param array<string, int|float> $weights
     */
    private function weightedPick(array $weights, SeededRandom $random): string
    {
        $total = (int) array_sum($weights);
        if ($total <= 0) {
            return 'processing';
        }
        $roll = $random->range(1, $total);
        $cursor = 0;
        foreach ($weights as $key => $weight) {
            $cursor += (int) $weight;
            if ($roll <= $cursor) {
                return (string) $key;
            }
        }

        return (string) array_key_first($weights);
    }
}

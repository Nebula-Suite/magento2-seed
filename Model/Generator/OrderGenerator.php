<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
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
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The "correct order" tier. Each order goes through the real quote -> submit service path (events,
 * indexers, stock, report rows), uses offline flatrate + check/money-order, then gets invoice /
 * shipment / credit-memo documents per a seeded status mix. created_at (order + grid) is rewritten to
 * a seeded historical date derived from the profile reference date — never wall-clock. Capped count;
 * each order is best-effort (a failure logs and is skipped, it does not abort the phase).
 */
class OrderGenerator implements GeneratorInterface
{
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
        private readonly CreditmemoItemCreationInterfaceFactory $creditmemoItemFactory
    ) {
    }

    /**
     * Parcel carriers used for shipment tracking numbers. carrier_code "custom" keeps Magento from
     * trying to reach a real carrier API for a status lookup.
     *
     * @var array<int, array{title:string, prefix:string}>
     */
    private const CARRIERS = [
        ['title' => 'PostNL', 'prefix' => '3STBJG'],
        ['title' => 'DHL Parcel', 'prefix' => 'JVGL0'],
        ['title' => 'DPD', 'prefix' => '05490'],
        ['title' => 'GLS', 'prefix' => 'ZX'],
    ];

    public function label(): string
    {
        return 'orders';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = $context->profile->get('orders', []);
        $count = (int) ($config['count'] ?? 0);
        if ($count < 1) {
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
        $created = 0;
        $documents = [];
        $paymentMethods = (array) ($config['payment_methods'] ?? ['checkmo']);

        for ($i = 1; $i <= $count; $i++) {
            $status = $this->weightedPick($statusMix, $random);

            try {
                $order = $this->placeOrder(
                    $context,
                    $productIds,
                    $customerIds,
                    $itemsRange,
                    $paymentMethods[$random->range(0, count($paymentMethods) - 1)],
                    $random
                );
            } catch (\Throwable $e) {
                $output->writeln(sprintf('  <comment>Order %d not placed: %s</comment>', $i, $e->getMessage()));
                continue;
            }
            if ($order === null) {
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
                $this->backdate((int) $order->getId(), $referenceTs, $spreadDays, $random);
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
            '  <info>%d orders created (%s).</info>',
            $created,
            $summary === [] ? 'none' : implode(', ', $summary)
        ));
    }

    /**
     * @param int[] $productIds
     * @param int[] $customerIds
     * @param array<int,int> $itemsRange
     */
    private function placeOrder(
        RunContext $context,
        array $productIds,
        array $customerIds,
        array $itemsRange,
        string $paymentMethod,
        SeededRandom $random
    ): ?Order {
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
            try {
                // Force-reload: the catalog phase cached these instances pre-index (is_salable=false);
                // the repository's per-request cache would otherwise hand back the stale, unsalable one.
                $product = $this->productRepository->getById($productId, false, null, true);
                $qty = $random->range(1, 3);
                $request = $product->getTypeId() === 'configurable'
                    ? $this->buildBuyRequest($product, $qty, $random)
                    : $qty;
                $result = $quote->addProduct($product, $request);
                if (is_string($result)) {
                    continue; // addProduct returns an error string rather than throwing
                }
                $added++;
            } catch (\Throwable) {
                // skip unaddable product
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
                    $this->buildTracks($random)
                );
                return;

            case 'complete':
                $this->shipOrder->execute($orderId, [], false, false, null, $this->buildTracks($random));
                return;

            case 'partially_refunded':
                $this->shipOrder->execute($orderId, [], false, false, null, $this->buildTracks($random));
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
    private function buildTracks(SeededRandom $random): array
    {
        $carrier = self::CARRIERS[$random->range(0, count(self::CARRIERS) - 1)];

        $track = $this->trackFactory->create();
        $track->setCarrierCode('custom');
        $track->setTitle($carrier['title']);
        $track->setTrackNumber(
            $carrier['prefix'] . str_pad((string) $random->range(1, 99999999), 9, '0', STR_PAD_LEFT)
        );

        return [$track];
    }

    /**
     * Backdate created_at on both the order and the grid via SQL only. We deliberately do NOT save the
     * order model here: the in-memory instance is stale after the document APIs ran, and saving it
     * would revert the freshly-resolved state/status.
     */
    private function backdate(int $orderId, int $referenceTs, int $spreadDays, SeededRandom $random): void
    {
        $offset = $random->range(0, max(1, $spreadDays)) * 86400 + $random->range(0, 86399);
        $createdAt = date('Y-m-d H:i:s', $referenceTs - $offset);

        $connection = $this->resource->getConnection();
        $connection->update(
            $this->resource->getTableName('sales_order'),
            ['created_at' => $createdAt],
            ['entity_id = ?' => $orderId]
        );
        $connection->update(
            $this->resource->getTableName('sales_order_grid'),
            ['created_at' => $createdAt],
            ['entity_id = ?' => $orderId]
        );
    }

    /** @return int[] purchasable top-level products of this profile (configurables + standalone simples; not children) */
    private function orderableProductIds(string $profileCode): array
    {
        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect('visibility')
            ->addFieldToFilter('sku', ['like' => 'sd-' . $profileCode . '-%'])
            ->addFieldToFilter('type_id', ['in' => ['simple', 'configurable']])
            ->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);

        return array_map('intval', $collection->getAllIds());
    }

    /**
     * Build a configurable buy request choosing one seeded option per super attribute (every
     * combination has a child because the catalog generates the full cartesian).
     */
    private function buildBuyRequest($product, int $qty, SeededRandom $random): \Magento\Framework\DataObject
    {
        $superAttribute = [];
        foreach ($product->getExtensionAttributes()->getConfigurableProductOptions() as $option) {
            $values = $option->getValues();
            if ($values === []) {
                continue;
            }
            $pick = $values[$random->range(0, count($values) - 1)];
            $superAttribute[(int) $option->getAttributeId()] = (int) $pick->getValueIndex();
        }

        return $this->dataObjectFactory->create(['data' => [
            'qty' => $qty,
            'super_attribute' => $superAttribute,
        ]]);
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

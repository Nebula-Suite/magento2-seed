<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Standing active carts from extras.abandoned_carts: real quotes with items for a slice of the
 * profile's customers, never submitted, backdated to the reference date so the abandoned-carts
 * report treats them as abandoned. Tracked; teardown deletes the quote and its items.
 */
class AbandonedCartGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly CartManagementInterface $cartManagement,
        private readonly CartRepositoryInterface $cartRepository,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'abandoned-carts';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['abandoned_carts'] ?? []);
        $count = (int) ($config['count'] ?? 0);
        if ($count < 1) {
            $output->writeln('  <comment>No abandoned cart config; skipping.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();
        $customers = $this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_CUSTOMER);
        $products = $this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_PRODUCT);
        if ($customers === [] || $products === []) {
            $output->writeln('  <comment>No customers or products for carts.</comment>');
            return;
        }

        [$itemsMin, $itemsMax] = array_pad((array) ($config['items'] ?? [1, 3]), 2, 1);
        $storeId = $context->getStore()?->storeViewId ?? 1;
        $created = 0;

        for ($i = 0; $i < min($count, count($customers)); $i++) {
            $customerId = (int) $customers[$i]['entity_id'];
            $naturalKey = 'qa-cart-' . $customerId;
            if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_QUOTE, $naturalKey) !== null) {
                continue;
            }

            $random = $context->sub('cart:' . $customerId);
            try {
                $cartId = (int) $this->cartManagement->createEmptyCartForCustomer($customerId);
                $quote = $this->cartRepository->get($cartId);
                $quote->setStoreId($storeId);

                $items = $random->range((int) $itemsMin, (int) $itemsMax);
                $added = 0;
                for ($n = 0; $n < $items; $n++) {
                    $sku = $products[$random->range(0, count($products) - 1)]['natural_key'];
                    try {
                        // Force-reload: the catalog phase cached these instances pre-index, and a stale
                        // one lands in the cart at price 0 and drops out of the saved totals.
                        $product = $this->productRepository->get($sku, false, null, true);
                        if ($product->getTypeId() !== 'simple') {
                            continue;
                        }
                        // addProduct reports some failures as a returned message instead of throwing.
                        if (is_string($quote->addProduct($product, $random->range(1, 2)))) {
                            continue;
                        }
                        $added++;
                    } catch (\Throwable) {
                        // Not salable here; try the next pick.
                    }
                }
                if ($added === 0) {
                    continue;
                }
                $quote->collectTotals();
                $this->cartRepository->save($quote);
            } catch (\Throwable $e) {
                $output->writeln(sprintf('  <comment>Cart for customer %d skipped: %s</comment>', $customerId, $e->getMessage()));
                continue;
            }

            // Backdate so the abandoned-carts report picks it up; not part of determinism.
            $this->resource->getConnection()->update(
                $this->resource->getTableName('quote'),
                ['updated_at' => $context->referenceDate . ' 12:00:00'],
                ['entity_id = ?' => $cartId]
            );

            $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_QUOTE, (string) $cartId, $naturalKey);
            $created++;
        }

        $output->writeln(sprintf('  <info>%d abandoned cart(s) created.</info>', $created));
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Catalog;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Siteation\Seed\Model\Tracking\ContentHash;
use Siteation\Seed\Model\Tracking\EntityTracker;

/**
 * Brings the stock of an existing declared product up to the profile's CSV when only its stock
 * columns changed. A reimport leaves the stock columns out, so this writes the MSI source items
 * (never the legacy stock item) itself.
 *
 * The tracker keeps per SKU a `product_stock` hash of all its source items as the seed last left
 * them. Source items that still hash to that value are the seed's and are rewritten; anything else
 * is a merchant edit and stays. A SKU without a stored hash is only adopted when its source items
 * already match the CSV, because an older seeded quantity cannot be told from an edit.
 * A SKU left without any source item gets the declared ones back, whatever the stored hash says.
 * A declared quantity without a status sets the status from the quantity. Declared stock is the `qty` and `is_in_stock` (or `quantity_and_stock_status`) cells per
 * `source_code`, `default` when the column is absent or blank.
 */
class StockReseeder
{
    private const DEFAULT_SOURCE = 'default';

    public function __construct(
        private readonly GetSourceItemsBySkuInterface $getSourceItems,
        private readonly SourceItemInterfaceFactory $sourceItemFactory,
        private readonly SourceItemsSaveInterface $sourceItemsSave,
        private readonly SourceRepositoryInterface $sourceRepository,
        private readonly EntityTracker $tracker
    ) {
    }

    /**
     * @param string $file
     * @return array<string, array<string, array{quantity: float|null, status: int|null}>> sku => source
     *     code => the quantity and status the CSV declares, SKUs that declare neither left out
     */
    public function declared(string $file): array
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Cannot read %s.', $file));
        }

        $header = (array) fgetcsv($handle, null, ',', '"', '\\');
        $columns = array_flip(array_map('strval', $header));
        $declared = [];
        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $sku = trim((string) ($row[$columns['sku'] ?? -1] ?? ''));
            if ($sku === '') {
                continue;
            }
            $cell = static fn (string $name): string => trim((string) ($row[$columns[$name] ?? -1] ?? ''));
            $quantity = $cell('qty') !== '' ? (float) $cell('qty') : null;
            $status = $this->status($cell('is_in_stock') !== '' ? $cell('is_in_stock') : $cell('quantity_and_stock_status'));
            if ($quantity === null && $status === null) {
                continue;
            }
            $declared[$sku][$cell('source_code') !== '' ? $cell('source_code') : self::DEFAULT_SOURCE] = [
                'quantity' => $quantity,
                'status' => $status,
            ];
        }
        fclose($handle);

        return $declared;
    }

    /**
     * @param string $code
     * @param string[] $existing declared SKUs already in the catalog
     * @param array<string, array<string, array{quantity: float|null, status: int|null}>> $declared
     * @return array{write: array<string, array<string, array{quantity: float|null, status: int|null}>>, adopt: string[], unknown: string[]}
     *     the SKUs whose source items the seed may rewrite, the ones that already match and only
     *     need their hash recorded, and the declared source codes that do not exist and were left out
     */
    public function plan(string $code, array $existing, array $declared): array
    {
        $plan = ['write' => [], 'adopt' => [], 'unknown' => []];
        foreach ($existing as $sku) {
            if (!isset($declared[$sku])) {
                continue;
            }
            $known = [];
            foreach ($declared[$sku] as $source => $values) {
                if ($this->sourceExists((string) $source)) {
                    $known[$source] = $values;
                } else {
                    $plan['unknown'][(string) $source] = (string) $source;
                }
            }
            if ($known === []) {
                continue;
            }
            $declared[$sku] = $known;
            $current = $this->current($sku);
            if ($current === []) {
                $plan['write'][$sku] = $declared[$sku];
                continue;
            }
            $stored = $this->tracker->contentHash($code, EntityTracker::TYPE_PRODUCT_STOCK, $sku);
            $matches = $this->matches($current, $declared[$sku]);
            $untouched = $stored === $this->hash($current);
            if ($matches && !$untouched) {
                $plan['adopt'][] = $sku;
            } elseif (!$matches && $untouched) {
                $plan['write'][$sku] = $declared[$sku];
            }
        }

        $plan['unknown'] = array_values($plan['unknown']);

        return $plan;
    }

    /**
     * @param string $runId
     * @param string $code
     * @param array{write: array<string, array<string, array{quantity: float|null, status: int|null}>>, adopt: string[], unknown: string[]} $plan
     * @param array<string, int> $ids product ids by SKU
     */
    public function apply(string $runId, string $code, array $plan, array $ids): void
    {
        $items = [];
        foreach ($plan['write'] as $sku => $sources) {
            $current = $this->current($sku);
            foreach ($sources as $source => $values) {
                $quantity = $values['quantity'] ?? $current[$source]['quantity'] ?? 0.0;
                $item = $this->sourceItemFactory->create();
                $item->setSku($sku);
                $item->setSourceCode($source);
                $item->setQuantity($quantity);
                $item->setStatus($values['status'] ?? $this->statusFor($values['quantity'], $quantity, $current[$source]['status'] ?? null));
                $items[] = $item;
            }
        }
        if ($items !== []) {
            $this->sourceItemsSave->execute($items);
        }

        $this->save($runId, $code, array_merge(array_keys($plan['write']), $plan['adopt']), $ids);
    }

    /**
     * Stores the stock a first import gave the SKUs it created.
     *
     * @param string $runId
     * @param string $code
     * @param array<string, int> $ids product ids by SKU of the products this run created
     * @param array<string, array<string, array{quantity: float|null, status: int|null}>> $declared
     */
    public function remember(string $runId, string $code, array $ids, array $declared): void
    {
        $this->save($runId, $code, array_keys(array_intersect_key($ids, $declared)), $ids);
    }

    /**
     * @param string $runId
     * @param string $code
     * @param string[] $skus
     * @param array<string, int> $ids
     */
    private function save(string $runId, string $code, array $skus, array $ids): void
    {
        foreach ($skus as $sku) {
            $current = $this->current((string) $sku);
            if ($current === [] || !isset($ids[$sku])) {
                continue;
            }
            $this->tracker->record($runId, $code, EntityTracker::TYPE_PRODUCT_STOCK, (string) $ids[$sku], (string) $sku);
            $this->tracker->saveContentHash($code, EntityTracker::TYPE_PRODUCT_STOCK, (string) $sku, $this->hash($current));
        }
    }

    /**
     * @param string $sku
     * @return array<string, array{quantity: float|null, status: int|null}> source code => its source item now
     */
    private function current(string $sku): array
    {
        $current = [];
        foreach ($this->getSourceItems->execute($sku) as $item) {
            $current[(string) $item->getSourceCode()] = ['quantity' => $item->getQuantity(), 'status' => $item->getStatus()];
        }
        ksort($current);

        return $current;
    }

    /**
     * @param array<string, array{quantity: float|null, status: int|null}> $current
     * @return string
     */
    private function hash(array $current): string
    {
        return ContentHash::of(['items' => (string) json_encode(array_map(
            static fn (array $item): array => [
                $item['quantity'] === null ? null : sprintf('%.4F', $item['quantity']),
                $item['status'],
            ],
            $current
        ))]);
    }

    /**
     * @param array<string, array{quantity: float|null, status: int|null}> $current
     * @param array<string, array{quantity: float|null, status: int|null}> $declared
     * @return bool whether every declared value is what the source items hold now
     */
    private function matches(array $current, array $declared): bool
    {
        foreach ($declared as $source => $values) {
            if (!isset($current[$source])) {
                return false;
            }
            if ($values['quantity'] !== null && abs((float) $current[$source]['quantity'] - $values['quantity']) > 0.00005) {
                return false;
            }
            if ($values['status'] !== null && $current[$source]['status'] !== $values['status']) {
                return false;
            }
        }

        return true;
    }

    private function sourceExists(string $code): bool
    {
        try {
            $this->sourceRepository->get($code);
        } catch (NoSuchEntityException) {
            return false;
        }

        return true;
    }

    /**
     * The status for a source item whose CSV row declares none: a declared quantity decides it, a
     * row without one keeps what the item has.
     *
     * @param float|null $declared
     * @param float $quantity
     * @param int|null $current
     * @return int
     */
    private function statusFor(?float $declared, float $quantity, ?int $current): int
    {
        return $declared === null ? ($current ?? ($quantity > 0 ? 1 : 0)) : ($quantity > 0 ? 1 : 0);
    }

    private function status(string $cell): ?int
    {
        return match (strtolower($cell)) {
            '1', 'in stock' => 1,
            '0', 'out of stock' => 0,
            default => null,
        };
    }
}

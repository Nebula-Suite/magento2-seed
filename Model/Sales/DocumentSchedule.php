<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Sales;

use Nebula\Seed\Model\Random\SeededRandom;

/**
 * Timestamps for an order and the documents that follow it: never before the order, never later
 * than now.
 */
class DocumentSchedule
{
    /**
     * The dashboard's Today tab covers the 7 whole days before today, so a refund has to be at
     * least a day old to show.
     */
    private const RECENT_REFUND_AGE = 86400;

    private function __construct(
        public readonly int $order,
        public readonly int $invoice,
        public readonly int $shipment,
        public readonly int $creditmemo
    ) {
    }

    /**
     * @param int $orderTs the order date the profile asks for
     * @param int $now
     * @param bool $recentRefund move the whole order up so its credit memo is one to two days old
     * @param SeededRandom $random
     * @return self
     */
    public static function plan(int $orderTs, int $now, bool $recentRefund, SeededRandom $random): self
    {
        $toInvoice = $random->range(300, 7200);
        $toShipment = $random->range(3600, 172800);
        $toRefund = $random->range(86400, 432000);

        $order = $recentRefund
            ? $now - self::RECENT_REFUND_AGE - $random->range(0, 86399) - $toInvoice - $toShipment - $toRefund
            : min($orderTs, $now);
        $invoice = min($order + $toInvoice, $now);
        $shipment = min($invoice + $toShipment, $now);

        return new self($order, $invoice, $shipment, min($shipment + $toRefund, $now));
    }
}

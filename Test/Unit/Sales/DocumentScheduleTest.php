<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Sales;

use Nebula\Seed\Model\Random\SeededRandom;
use Nebula\Seed\Model\Sales\DocumentSchedule;
use PHPUnit\Framework\TestCase;

class DocumentScheduleTest extends TestCase
{
    private const NOW = 1798560000;

    public function testDocumentsFollowTheOrder(): void
    {
        $random = new SeededRandom(1);
        $orderTs = self::NOW - 90 * 86400;

        for ($i = 0; $i < 100; $i++) {
            $schedule = DocumentSchedule::plan($orderTs, self::NOW, false, $random);
            self::assertSame($orderTs, $schedule->order);
            self::assertGreaterThan($schedule->order, $schedule->invoice);
            self::assertGreaterThan($schedule->invoice, $schedule->shipment);
            self::assertGreaterThan($schedule->shipment, $schedule->creditmemo);
            self::assertLessThanOrEqual($orderTs + 8 * 86400, $schedule->creditmemo);
        }
    }

    public function testNothingIsDatedInTheFuture(): void
    {
        $random = new SeededRandom(1);

        foreach ([self::NOW - 600, self::NOW + 30 * 86400] as $orderTs) {
            $schedule = DocumentSchedule::plan($orderTs, self::NOW, false, $random);
            self::assertSame(min($orderTs, self::NOW), $schedule->order);
            self::assertGreaterThanOrEqual($schedule->order, $schedule->invoice);
            self::assertLessThanOrEqual(self::NOW, $schedule->creditmemo);
        }
    }

    public function testARecentRefundIsOneToTwoDaysOldAndFollowsItsOrder(): void
    {
        $random = new SeededRandom(1);

        for ($i = 0; $i < 100; $i++) {
            $schedule = DocumentSchedule::plan(0, self::NOW, true, $random);
            self::assertLessThanOrEqual(self::NOW - 86400, $schedule->creditmemo);
            self::assertGreaterThan(self::NOW - 2 * 86400, $schedule->creditmemo);
            self::assertGreaterThan($schedule->order, $schedule->invoice);
            self::assertGreaterThan($schedule->shipment, $schedule->creditmemo);
        }
    }
}

<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Activation;

use PHPUnit\Framework\TestCase;
use Nebula\Seed\Model\Activation\ReapplyPlan;

class ReapplyPlanTest extends TestCase
{
    private const PER_PAGE = 'catalog/frontend/grid_per_page';

    public function testReplacesValueThatStillEqualsLastAppliedDefault(): void
    {
        self::assertSame(
            [self::PER_PAGE => '12'],
            ReapplyPlan::writes([self::PER_PAGE => '12'], [self::PER_PAGE => '24'], [self::PER_PAGE => '24'], [], [self::PER_PAGE])
        );
    }

    public function testReplacesValueThatEqualsAListedPreviousDefaultWithoutSnapshot(): void
    {
        self::assertSame(
            [self::PER_PAGE => '12'],
            ReapplyPlan::writes([self::PER_PAGE => '12'], [self::PER_PAGE => '24'], [], [self::PER_PAGE => ['24']], [self::PER_PAGE])
        );
    }

    public function testKeepsValueTheMerchantSet(): void
    {
        self::assertSame(
            [],
            ReapplyPlan::writes([self::PER_PAGE => '12'], [self::PER_PAGE => '36'], [self::PER_PAGE => '24'], [self::PER_PAGE => ['24']], [self::PER_PAGE])
        );
    }

    public function testKeepsMerchantValueWhenNothingIsKnownAboutEarlierDefaults(): void
    {
        self::assertSame(
            [],
            ReapplyPlan::writes([self::PER_PAGE => '12'], [self::PER_PAGE => '24'], [], [], [self::PER_PAGE])
        );
    }

    public function testWritesPathNewToTheProfile(): void
    {
        self::assertSame(
            ['nebula_storefront/catalog/new_flag' => '1'],
            ReapplyPlan::writes(['nebula_storefront/catalog/new_flag' => '1'], [], [], [], [self::PER_PAGE])
        );
    }

    public function testLeavesRowTheMerchantRemovedToInherit(): void
    {
        self::assertSame([], ReapplyPlan::writes([self::PER_PAGE => '12'], [], [], [], [self::PER_PAGE]));
        self::assertSame([], ReapplyPlan::writes([self::PER_PAGE => '12'], [], [self::PER_PAGE => '24'], [], []));
    }

    public function testSkipsValueAlreadyCurrent(): void
    {
        self::assertSame(
            [],
            ReapplyPlan::writes([self::PER_PAGE => '12'], [self::PER_PAGE => '12'], [self::PER_PAGE => '24'], [], [self::PER_PAGE])
        );
    }

    public function testRemovesDroppedPathWhileItStillHoldsTheShippedValue(): void
    {
        self::assertSame(
            [self::PER_PAGE],
            ReapplyPlan::removals([], [self::PER_PAGE => '24'], [self::PER_PAGE => '24'])
        );
    }

    public function testKeepsDroppedPathTheMerchantChanged(): void
    {
        self::assertSame([], ReapplyPlan::removals([], [self::PER_PAGE => '36'], [self::PER_PAGE => '24']));
    }

    public function testKeepsPathsStillShippedOrAlreadyGone(): void
    {
        self::assertSame(
            [],
            ReapplyPlan::removals([self::PER_PAGE => '12'], [self::PER_PAGE => '24'], [self::PER_PAGE => '24', 'a/b/c' => '1'])
        );
    }
}

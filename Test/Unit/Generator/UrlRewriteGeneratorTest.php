<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\CatalogUrlRewrite\Model\CategoryUrlRewriteGenerator;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Nebula\Seed\Model\Generator\UrlRewriteGenerator;
use Nebula\Seed\Model\Profile\Profile;
use Nebula\Seed\Model\Random\SeededRandom;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Run\StoreContext;
use Nebula\Seed\Model\Store\ViewUrlRewrites;
use Nebula\Seed\Model\Tracking\EntityTracker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

class UrlRewriteGeneratorTest extends TestCase
{
    /** @var array<string, mixed> filter of the stale rewrite sweep */
    private array $deleted = [];

    /** @var array<int, int> synced view id => root category id */
    private array $synced = [];

    public function testMerchantViewOnTheSameRootIsSyncedAndNotSwept(): void
    {
        $this->runWith([1 => 2, 2 => 2, 3 => 2, 9 => 50], new StoreContext(1, 1, 1, 2, [1], [1 => 'en_IE']));

        self::assertSame([2 => 2, 3 => 2], $this->synced);
        self::assertSame([0, 1, 9], $this->deleted['store_id']);
    }

    public function testExtraViewOfTheRunIsSyncedOnce(): void
    {
        $this->runWith(
            [1 => 2, 20 => 2],
            new StoreContext(1, 1, 1, 2, [1], [1 => 'en_IE', 20 => 'nl_NL'], ['nl' => 20])
        );

        self::assertSame([20 => 2], $this->synced);
    }

    public function testSingleViewSweepsEveryStore(): void
    {
        $this->runWith([1 => 2, 9 => 50], new StoreContext(1, 1, 1, 2, [1], [1 => 'en_IE']));

        self::assertSame([], $this->synced);
        self::assertArrayNotHasKey('store_id', $this->deleted);
    }

    /**
     * @param array<int, int> $roots store view id => root category id
     * @param StoreContext $store
     * @return void
     */
    private function runWith(array $roots, StoreContext $store): void
    {
        $views = [];
        foreach ([0 => 0] + $roots as $id => $root) {
            $view = $this->createStub(Store::class);
            $view->method('getId')->willReturn($id);
            $view->method('getRootCategoryId')->willReturn($root);
            $views[$id] = $view;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(static fn (int $id): Store => $views[$id]);
        $storeManager->method('getStores')->willReturnCallback(
            static fn (bool $withDefault = false): array => $withDefault ? $views : array_diff_key($views, [0 => 0])
        );
        $urlPersist = $this->createStub(UrlPersistInterface::class);
        $urlPersist->method('deleteByData')->willReturnCallback(function (array $data): void {
            $this->deleted = $data;
        });
        $viewUrlRewrites = $this->createStub(ViewUrlRewrites::class);
        $viewUrlRewrites->method('sync')->willReturnCallback(function (int $storeId, int $rootId): int {
            self::assertArrayNotHasKey($storeId, $this->synced);
            $this->synced[$storeId] = $rootId;
            return 1;
        });
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn(
            [['entity_type' => EntityTracker::TYPE_CATEGORY, 'entity_id' => '5', 'natural_key' => 'skincare']]
        );
        $context = new RunContext('run', 1, new Profile(['code' => 'beauty']), '2026-10-01', new SeededRandom(1));
        $context->setStore($store);

        (new UrlRewriteGenerator(
            $this->createStub(CategoryRepositoryInterface::class),
            $this->createStub(CategoryUrlRewriteGenerator::class),
            $urlPersist,
            $tracker,
            $viewUrlRewrites,
            $storeManager
        ))->generate($context, new NullOutput());
    }
}

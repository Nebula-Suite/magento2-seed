<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit;

use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Eav\Api\AttributeGroupRepositoryInterface;
use Magento\Eav\Api\AttributeSetRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Catalog\AttributeUsage;
use Siteation\Seed\Model\Cleaner;
use Siteation\Seed\Model\ResidueCleaner;
use Siteation\Seed\Model\Media\ContentAssetLookupGuard;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class CleanerTest extends TestCase
{
    public function testRemovesEveryAttributeSetTheProfileCreated(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SET, 'entity_id' => '102', 'natural_key' => 'Fragrance'],
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SET, 'entity_id' => '101', 'natural_key' => 'Skincare'],
        ]);
        $deleted = [];
        $sets = $this->createStub(AttributeSetRepositoryInterface::class);
        $sets->method('deleteById')->willReturnCallback(function (int $id) use (&$deleted): bool {
            $deleted[] = $id;
            return true;
        });

        $removed = $this->cleaner([EntityTracker::class => $tracker, AttributeSetRepositoryInterface::class => $sets])
            ->clean('beauty', null, new NullOutput());

        self::assertSame([102, 101], $deleted);
        self::assertSame(2, $removed);
    }

    public function testRemovesCreatedAttributeGroupsBeforeTheirSet(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_GROUP, 'entity_id' => '31', 'natural_key' => 'Tools/Power'],
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SET, 'entity_id' => '101', 'natural_key' => 'Tools'],
        ]);
        $deleted = [];
        $groups = $this->createStub(AttributeGroupRepositoryInterface::class);
        $groups->method('deleteById')->willReturnCallback(function (int $id) use (&$deleted): bool {
            $deleted[] = ['group', $id];
            return true;
        });
        $sets = $this->createStub(AttributeSetRepositoryInterface::class);
        $sets->method('deleteById')->willReturnCallback(function (int $id) use (&$deleted): bool {
            $deleted[] = ['set', $id];
            return true;
        });

        $removed = $this->cleaner([
            EntityTracker::class => $tracker,
            AttributeGroupRepositoryInterface::class => $groups,
            AttributeSetRepositoryInterface::class => $sets,
        ])->clean('beauty', null, new NullOutput());

        self::assertSame([['group', 31], ['set', 101]], $deleted);
        self::assertSame(2, $removed);
    }

    public function testRemovesOnlyTheAddedOptionsOfAnExtendedAttribute(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_OPTION, 'entity_id' => '502', 'natural_key' => 'color/Rose Gold'],
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_OPTION, 'entity_id' => '501', 'natural_key' => 'color/Teal'],
        ]);
        $deleted = [];
        $options = $this->createStub(ProductAttributeOptionManagementInterface::class);
        $options->method('delete')->willReturnCallback(function (string $code, int $id) use (&$deleted): bool {
            $deleted[] = [$code, $id];
            return true;
        });
        $attributes = $this->createMock(\Magento\Catalog\Api\ProductAttributeRepositoryInterface::class);
        $attributes->expects(self::never())->method('deleteById');

        $removed = $this->cleaner([
            EntityTracker::class => $tracker,
            ProductAttributeOptionManagementInterface::class => $options,
            \Magento\Catalog\Api\ProductAttributeRepositoryInterface::class => $attributes,
        ])->clean('beauty', null, new NullOutput());

        self::assertSame([['color', 502], ['color', 501]], $deleted);
        self::assertSame(2, $removed);
    }

    public function testRevertsAConvertedSwatchAttributeToADropdownWithoutDeletingIt(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SWATCH, 'entity_id' => 'color', 'natural_key' => 'color'],
        ]);
        $attribute = new class () extends \Magento\Catalog\Model\ResourceModel\Eav\Attribute {
            public function __construct()
            {
            }
        };
        $attributes = $this->createMock(\Magento\Catalog\Api\ProductAttributeRepositoryInterface::class);
        $attributes->method('get')->with('color')->willReturn($attribute);
        $attributes->expects(self::once())->method('save')->with($attribute);
        $attributes->expects(self::never())->method('deleteById');

        $removed = $this->cleaner([
            EntityTracker::class => $tracker,
            \Magento\Catalog\Api\ProductAttributeRepositoryInterface::class => $attributes,
        ])->clean('beauty', null, new NullOutput());

        self::assertSame('dropdown', $attribute->getData('swatch_input_type'));
        self::assertSame(1, $removed);
    }

    public function testRemovesAnAttributeSetOnlyAfterTheProductsEvenWhenItWasTrackedLast(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SET, 'entity_id' => '129', 'natural_key' => 'Cleaning'],
            ['entity_type' => EntityTracker::TYPE_PRODUCT, 'entity_id' => '9', 'natural_key' => 'PURE-1'],
        ]);
        $deleted = [];
        $products = $this->createStub(\Magento\Catalog\Api\ProductRepositoryInterface::class);
        $products->method('deleteById')->willReturnCallback(function (string $sku) use (&$deleted): bool {
            $deleted[] = $sku;
            return true;
        });
        $sets = $this->createStub(AttributeSetRepositoryInterface::class);
        $sets->method('deleteById')->willReturnCallback(function (int $id) use (&$deleted): bool {
            $deleted[] = $id;
            return true;
        });

        $this->cleaner([
            EntityTracker::class => $tracker,
            \Magento\Catalog\Api\ProductRepositoryInterface::class => $products,
            AttributeSetRepositoryInterface::class => $sets,
        ])->clean('pure', null, new NullOutput());

        self::assertSame(['PURE-1', 129], $deleted);
    }

    public function testKeepsAnAttributeSetThatOtherProductsStillUse(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SET, 'entity_id' => '129', 'natural_key' => 'Cleaning'],
        ]);
        $usage = $this->createStub(AttributeUsage::class);
        $usage->method('productCountInSet')->willReturn(3);
        $sets = $this->createMock(AttributeSetRepositoryInterface::class);
        $sets->expects(self::never())->method('deleteById');

        $removed = $this->cleaner([
            EntityTracker::class => $tracker,
            AttributeUsage::class => $usage,
            AttributeSetRepositoryInterface::class => $sets,
        ])->clean('pure', null, new NullOutput());

        self::assertSame(0, $removed);
    }

    public function testKeepsAnAttributeAndItsOptionsWhileAnotherProfileUsesItAsAConfigurableAxis(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE, 'entity_id' => 'scent', 'natural_key' => 'scent'],
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_OPTION, 'entity_id' => '7', 'natural_key' => 'colour/Teal'],
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE, 'entity_id' => 'colour', 'natural_key' => 'colour'],
        ]);
        $usage = $this->createStub(AttributeUsage::class);
        $usage->method('configurableAxisCodes')->willReturn(['colour']);
        $deleted = [];
        $attributes = $this->createStub(\Magento\Catalog\Api\ProductAttributeRepositoryInterface::class);
        $attributes->method('deleteById')->willReturnCallback(function (string $code) use (&$deleted): bool {
            $deleted[] = $code;
            return true;
        });
        $options = $this->createMock(ProductAttributeOptionManagementInterface::class);
        $options->expects(self::never())->method('delete');

        $removed = $this->cleaner([
            EntityTracker::class => $tracker,
            AttributeUsage::class => $usage,
            \Magento\Catalog\Api\ProductAttributeRepositoryInterface::class => $attributes,
            ProductAttributeOptionManagementInterface::class => $options,
        ])->clean('pure', null, new NullOutput());

        self::assertSame(['scent'], $deleted);
        self::assertSame(1, $removed);
    }

    public function testKeepsTheTrackerRowOfAnAttributeSetItKept(): void
    {
        $tracker = $this->createMock(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SET, 'entity_id' => '129', 'natural_key' => 'Cleaning'],
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SET, 'entity_id' => '130', 'natural_key' => 'Soap'],
        ]);
        $usage = $this->createStub(AttributeUsage::class);
        $usage->method('productCountInSet')->willReturnCallback(fn (int $id): int => $id === 129 ? 3 : 0);
        $tracker->expects(self::once())->method('delete')
            ->with('pure', null, [EntityTracker::TYPE_ATTRIBUTE_SET => ['129']]);

        $this->cleaner([
            EntityTracker::class => $tracker,
            AttributeUsage::class => $usage,
        ])->clean('pure', null, new NullOutput());
    }

    public function testRemovesTheOwnAxisAttributeEvenWhenAnOptionRowWasRecordedAfterTheProducts(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_OPTION, 'entity_id' => '7', 'natural_key' => 'colour/Teal'],
            ['entity_type' => EntityTracker::TYPE_PRODUCT, 'entity_id' => '9', 'natural_key' => 'PURE-1'],
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE, 'entity_id' => 'colour', 'natural_key' => 'colour'],
        ]);
        $productsDeleted = false;
        $products = $this->createStub(\Magento\Catalog\Api\ProductRepositoryInterface::class);
        $products->method('deleteById')->willReturnCallback(function () use (&$productsDeleted): bool {
            $productsDeleted = true;
            return true;
        });
        $usage = $this->createStub(AttributeUsage::class);
        $usage->method('configurableAxisCodes')->willReturnCallback(
            function () use (&$productsDeleted): array {
                return $productsDeleted ? [] : ['colour'];
            }
        );
        $deleted = [];
        $attributes = $this->createStub(\Magento\Catalog\Api\ProductAttributeRepositoryInterface::class);
        $attributes->method('deleteById')->willReturnCallback(function (string $code) use (&$deleted): bool {
            $deleted[] = $code;
            return true;
        });

        $this->cleaner([
            EntityTracker::class => $tracker,
            AttributeUsage::class => $usage,
            \Magento\Catalog\Api\ProductRepositoryInterface::class => $products,
            \Magento\Catalog\Api\ProductAttributeRepositoryInterface::class => $attributes,
        ])->clean('pure', null, new NullOutput());

        self::assertSame(['colour'], $deleted);
    }

    public function testKeepsAConfigValueAnotherProfileStillTracks(): void
    {
        $shared = 'default/0/general/locale/code';
        $own = 'stores/5/design/theme/theme_id';
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_CONFIG, 'entity_id' => $own, 'natural_key' => $own],
            ['entity_type' => EntityTracker::TYPE_CONFIG, 'entity_id' => $shared, 'natural_key' => $shared],
        ]);
        $tracker->method('isTrackedElsewhere')->willReturnCallback(
            fn (?string $profile, ?string $runId, string $type, string $key): bool => $profile === 'beauty' && $key === $shared
        );
        $extras = $this->createMock(\Siteation\Seed\Model\ExtrasRemover::class);
        $extras->expects(self::once())->method('remove')->with(EntityTracker::TYPE_CONFIG, $own, $own)->willReturn(true);

        $removed = $this->cleaner([EntityTracker::class => $tracker, \Siteation\Seed\Model\ExtrasRemover::class => $extras])
            ->clean('beauty', null, new NullOutput());

        self::assertSame(1, $removed);
    }

    public function testSkipsTheAssetLookupWhileDeletingCmsContent(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_CMS_BLOCK, 'entity_id' => '7', 'natural_key' => 'beauty-hero'],
            ['entity_type' => EntityTracker::TYPE_CMS_PAGE, 'entity_id' => '9', 'natural_key' => 'beauty-about'],
        ]);
        $guard = new ContentAssetLookupGuard();
        $activeDuringDelete = [];
        $blocks = $this->createStub(BlockRepositoryInterface::class);
        $blocks->method('deleteById')->willReturnCallback(function () use ($guard, &$activeDuringDelete): bool {
            $activeDuringDelete[] = $guard->isActive();
            return true;
        });
        $pages = $this->createStub(PageRepositoryInterface::class);
        $pages->method('deleteById')->willReturnCallback(function () use ($guard, &$activeDuringDelete): bool {
            $activeDuringDelete[] = $guard->isActive();
            return true;
        });

        $removed = $this->cleaner([
            EntityTracker::class => $tracker,
            BlockRepositoryInterface::class => $blocks,
            PageRepositoryInterface::class => $pages,
            ContentAssetLookupGuard::class => $guard,
        ])->clean('beauty', null, new NullOutput());

        self::assertSame(2, $removed);
        self::assertSame([true, true], $activeDuringDelete);
        self::assertFalse($guard->isActive());
    }

    public function testSalesResidueIsCleanedForTrackedAndBulkOrdersAndDeletedProducts(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_PRODUCT, 'entity_id' => '4', 'natural_key' => 'SKU-A'],
            ['entity_type' => EntityTracker::TYPE_ORDER, 'entity_id' => '9', 'natural_key' => '000000009'],
            ['entity_type' => EntityTracker::TYPE_BULK_ORDER, 'entity_id' => '10', 'natural_key' => '000000010'],
        ]);
        $orders = $this->createStub(\Magento\Sales\Api\OrderRepositoryInterface::class);
        $orders->method('get')->willReturn($this->createStub(\Magento\Sales\Api\Data\OrderInterface::class));
        $resource = $this->createStub(\Magento\Framework\App\ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->createStub(\Magento\Framework\DB\Adapter\AdapterInterface::class));
        $residue = $this->createMock(ResidueCleaner::class);
        $residue->method('salesReferences')->willReturnOnConsecutiveCalls(
            ['quotes' => [3], 'shipments' => [], 'reservations' => [['order_id' => 9, 'increment_id' => '000000009', 'skus' => [], 'stock_ids' => []]]],
            ['quotes' => [], 'shipments' => [5], 'reservations' => []]
        );
        $residue->expects(self::once())->method('removeSalesResidue')->with(
            [9, 10],
            ['quotes' => [3], 'shipments' => [5], 'reservations' => [['order_id' => 9, 'increment_id' => '000000009', 'skus' => [], 'stock_ids' => []]]]
        );
        $residue->expects(self::once())->method('removeProductAggregates')->with([4]);

        $this->cleaner([
            EntityTracker::class => $tracker,
            ResidueCleaner::class => $residue,
            \Magento\Sales\Api\OrderRepositoryInterface::class => $orders,
            \Magento\Framework\App\ResourceConnection::class => $resource,
        ])->clean('beauty', null, new NullOutput());
    }

    private function residueStub(): ResidueCleaner
    {
        $residue = $this->createStub(ResidueCleaner::class);
        $residue->method('salesReferences')->willReturn(['quotes' => [], 'shipments' => [], 'reservations' => []]);

        return $residue;
    }

    /** @param array<class-string, object> $overrides */
    public function testRemovesTheStoreLabelsTheTranslationsCreated(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_OPTION_STORE_LABEL, 'entity_id' => '12', 'natural_key' => 'material/Oak@20'],
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_STORE_LABEL, 'entity_id' => '3', 'natural_key' => 'material@20'],
        ]);
        $deleted = [];
        $values = $this->createStub(\Siteation\Seed\Model\Translation\StoreValues::class);
        $values->method('deleteLabel')->willReturnCallback(function (string $kind, int $id) use (&$deleted): void {
            $deleted[] = [$kind, $id];
        });

        $removed = $this->cleaner([
            EntityTracker::class => $tracker,
            \Siteation\Seed\Model\Translation\StoreValues::class => $values,
        ])->clean('qa', null, new NullOutput());

        self::assertSame(2, $removed);
        self::assertEqualsCanonicalizing([['option', 12], ['attribute', 3]], $deleted);
    }

    private function cleaner(array $overrides): Cleaner
    {
        $arguments = [];
        foreach ((new \ReflectionClass(Cleaner::class))->getConstructor()->getParameters() as $parameter) {
            $type = (string) $parameter->getType();
            $arguments[] = $overrides[$type] ?? ($type === ResidueCleaner::class ? $this->residueStub() : $this->createStub($type));
        }

        return new Cleaner(...$arguments);
    }
}

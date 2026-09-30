<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\Data\ProductAttributeInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Eav\Api\AttributeManagementInterface;
use Magento\Eav\Api\AttributeSetRepositoryInterface;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Api\Data\AttributeOptionLabelInterfaceFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\Set;
use Magento\Eav\Model\Entity\Attribute\SetFactory as AttributeSetFactory;
use Magento\Eav\Model\Entity\Type;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\SchemaGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class SchemaGeneratorTest extends TestCase
{
    /** @var array<int, array{string, int}> set name and id per created set */
    private array $created = [];

    /** @var array<int, array{int, string}> set id and attribute code per assignment */
    private array $assigned = [];

    /** @var array<int, array{string, string, string}> type, entity id and natural key per tracked row */
    private array $tracked = [];

    public function testCreatesEveryListedSetAndAssignsItsAttributes(): void
    {
        $this->generator()->generate($this->context([
            'sets' => [
                ['name' => 'Skincare', 'based_on' => 'Default', 'attributes' => ['brand', 'skin_type']],
                ['name' => 'Fragrance', 'based_on' => 'Default', 'attributes' => ['brand', 'concentration']],
            ],
        ]), new NullOutput());

        self::assertSame([['Skincare', 101], ['Fragrance', 102]], $this->created);
        self::assertSame(
            [[101, 'brand'], [101, 'skin_type'], [102, 'brand'], [102, 'concentration']],
            $this->assigned
        );
        self::assertSame([
            [EntityTracker::TYPE_ATTRIBUTE_SET, '101', 'Skincare'],
            [EntityTracker::TYPE_ATTRIBUTE_SET, '102', 'Fragrance'],
        ], $this->tracked);
    }

    public function testSingleSetShapeStillCreatesOneSet(): void
    {
        $this->generator()->generate($this->context([
            'set' => ['name' => 'Siteation Furniture', 'based_on' => 'Default', 'attributes' => ['color']],
        ]), new NullOutput());

        self::assertSame([['Siteation Furniture', 101]], $this->created);
        self::assertSame([[101, 'color']], $this->assigned);
        self::assertSame([[EntityTracker::TYPE_ATTRIBUTE_SET, '101', 'Siteation Furniture']], $this->tracked);
    }

    public function testSkipsSetsAnEarlierRunCreated(): void
    {
        $this->generator(['Skincare' => '90'])->generate($this->context([
            'sets' => [
                ['name' => 'Skincare', 'attributes' => ['brand']],
                ['name' => 'Fragrance', 'attributes' => ['brand']],
            ],
        ]), new NullOutput());

        self::assertSame([['Fragrance', 101]], $this->created);
        self::assertSame([[101, 'brand']], $this->assigned);
    }

    /**
     * @param array<string, string> $alreadyTracked set name to entity id from an earlier run
     */
    private function generator(array $alreadyTracked = []): SchemaGenerator
    {
        $entityType = $this->createStub(Type::class);
        $entityType->method('getId')->willReturn(4);
        $entityType->method('getDefaultAttributeSetId')->willReturn(4);
        $eavConfig = $this->createStub(EavConfig::class);
        $eavConfig->method('getEntityType')->willReturn($entityType);

        $nextId = 101;
        $setFactory = $this->createStub(AttributeSetFactory::class);
        $setFactory->method('create')->willReturnCallback(function () use (&$nextId): Set {
            $id = $nextId++;
            $name = '';
            $set = $this->createStub(Set::class);
            $set->method('setAttributeSetName')->willReturnCallback(
                function (string $value) use (&$name, $set): Set {
                    $name = $value;
                    return $set;
                }
            );
            $set->method('initFromSkeleton')->willReturnCallback(function () use (&$name, $id, $set): Set {
                $this->created[] = [$name, $id];
                return $set;
            });
            $set->method('getId')->willReturn($id);
            $set->method('getDefaultGroupId')->willReturn(7);

            return $set;
        });
        $setRepository = $this->createStub(AttributeSetRepositoryInterface::class);
        $setRepository->method('save')->willReturnArgument(0);

        $management = $this->createStub(AttributeManagementInterface::class);
        $management->method('assign')->willReturnCallback(
            function (string $entity, int $setId, int $groupId, string $code): int {
                $this->assigned[] = [$setId, $code];
                return 1;
            }
        );

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('findEntityId')->willReturnCallback(
            fn (string $profile, string $type, string $key): ?string => $alreadyTracked[$key] ?? null
        );
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key): void {
                $this->tracked[] = [$type, $id, $key];
            }
        );

        return new SchemaGenerator(
            $this->createStub(ProductAttributeRepositoryInterface::class),
            $this->createStub(ProductAttributeInterfaceFactory::class),
            $this->createStub(AttributeOptionInterfaceFactory::class),
            $this->createStub(AttributeOptionLabelInterfaceFactory::class),
            $setFactory,
            $setRepository,
            $management,
            $eavConfig,
            $tracker
        );
    }

    /** @param array<string, mixed> $attributes */
    private function context(array $attributes): RunContext
    {
        $profile = new Profile(['code' => 'beauty', 'attributes' => ['definitions' => []] + $attributes]);

        return new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
    }
}

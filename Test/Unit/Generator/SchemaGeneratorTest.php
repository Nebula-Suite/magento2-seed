<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\Data\ProductAttributeInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Api\AttributeManagementInterface;
use Magento\Eav\Api\AttributeSetRepositoryInterface;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Api\Data\AttributeOptionLabelInterfaceFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Eav\Model\Entity\Attribute\Set;
use Magento\Eav\Model\Entity\Attribute\SetFactory as AttributeSetFactory;
use Magento\Eav\Model\Entity\Type;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testStringOptionsStayPlainOptionsWithoutSwatchData(): void
    {
        $saved = $this->generateAttribute(['code' => 'finish', 'input' => 'select', 'options' => ['Matte', 'Dewy']]);

        self::assertSame(['Matte', 'Dewy'], array_map(fn (DataObject $o) => $o->getLabel(), $saved->getOptions()));
        self::assertNull($saved->getData('swatchvisual'));
        self::assertNull($saved->getData('swatchtext'));
        self::assertNull($saved->getData('swatch_input_type'));
    }

    public function testObjectOptionsCreateOptionsAndVisualSwatches(): void
    {
        $saved = $this->generateAttribute([
            'code' => 'shade',
            'input' => 'select',
            'swatch_input_type' => 'visual',
            'options' => [
                ['label' => '01C Porcelain Cool', 'swatch' => '#ECDFDF'],
                ['label' => '01N Porcelain Neutral', 'swatch' => '#F7E2D4'],
            ],
        ]);

        self::assertSame(
            ['01C Porcelain Cool', '01N Porcelain Neutral'],
            array_map(fn (DataObject $o) => $o->getLabel(), $saved->getOptions())
        );
        self::assertSame('visual', $saved->getData('swatch_input_type'));
        self::assertSame(
            ['value' => ['option_1' => [0 => '01C Porcelain Cool'], 'option_2' => [0 => '01N Porcelain Neutral']],
                'order' => ['option_1' => 0, 'option_2' => 1]],
            $saved->getData('optionvisual')
        );
        self::assertSame(
            ['value' => ['option_1' => '#ECDFDF', 'option_2' => '#F7E2D4']],
            $saved->getData('swatchvisual')
        );
    }

    public function testObjectOptionsWithoutDeclaredTypeGetTextSwatchesUnlessAllHex(): void
    {
        $saved = $this->generateAttribute([
            'code' => 'volume_size',
            'input' => 'select',
            'options' => [['label' => '5 ml', 'swatch' => '5 ml'], ['label' => '8 ml', 'swatch' => '8 ml']],
        ]);

        self::assertSame('text', $saved->getData('swatch_input_type'));
        self::assertSame(
            ['value' => ['option_1' => [0 => '5 ml'], 'option_2' => [0 => '8 ml']]],
            $saved->getData('swatchtext')
        );
        self::assertSame(
            ['option_1' => [0 => '5 ml'], 'option_2' => [0 => '8 ml']],
            $saved->getData('optiontext')['value']
        );
    }

    public function testMixedStringAndObjectOptionsAreBothAccepted(): void
    {
        $saved = $this->generateAttribute([
            'code' => 'shade',
            'input' => 'select',
            'swatch_input_type' => 'visual',
            'options' => ['Plain', ['label' => 'Red', 'swatch' => '#FF0000']],
        ]);

        self::assertSame(['Plain', 'Red'], array_map(fn (DataObject $o) => $o->getLabel(), $saved->getOptions()));
        self::assertSame(['value' => ['option_2' => '#FF0000']], $saved->getData('swatchvisual'));
    }

    #[DataProvider('inputProvider')]
    public function testInputMapsToFrontendInputAndLeavesStorageToMagento(
        string $input,
        string $frontendInput,
        ?string $frontendClass
    ): void {
        $saved = $this->generateAttribute(['code' => 'probe', 'input' => $input, 'options' => ['A']]);

        self::assertSame($frontendInput, $saved->getFrontendInput());
        self::assertSame($frontendClass, $saved->getFrontendClass());
        self::assertNull($saved->getBackendType());
        self::assertNull($saved->getSourceModel());
    }

    /**
     * @return array<string, array{string, string, ?string}>
     */
    public static function inputProvider(): array
    {
        return [
            'select' => ['select', 'select', null],
            'boolean' => ['boolean', 'boolean', null],
            'multiselect' => ['multiselect', 'multiselect', null],
            'textarea' => ['textarea', 'textarea', null],
            'date' => ['date', 'date', null],
            'price' => ['price', 'price', null],
            'text' => ['text', 'text', null],
            'number' => ['number', 'text', 'validate-number'],
        ];
    }

    #[DataProvider('inputProvider')]
    public function testOnlyInputsMagentoAllowsAreFilterable(string $input, string $frontendInput, ?string $class): void
    {
        $saved = $this->generateAttribute(['code' => 'probe', 'input' => $input, 'options' => ['A']]);

        $expected = !in_array($frontendInput, ['date', 'text', 'textarea'], true);
        self::assertSame($expected, (bool) $saved->getIsFilterable());
    }

    #[DataProvider('inputProvider')]
    public function testFilterableAttributesAreFilterableInSearch(string $input, string $frontendInput, ?string $class): void
    {
        $saved = $this->generateAttribute(['code' => 'probe', 'input' => $input, 'options' => ['A']]);

        self::assertSame((bool) $saved->getIsFilterable(), (bool) $saved->getIsFilterableInSearch());
    }

    public function testFilterableInSearchCanBeSwitchedOff(): void
    {
        $saved = $this->generateAttribute(
            ['code' => 'probe', 'input' => 'select', 'options' => ['A'], 'filterable_in_search' => false]
        );

        self::assertTrue((bool) $saved->getIsFilterable());
        self::assertFalse((bool) $saved->getIsFilterableInSearch());
    }

    public function testFilterableCanBeSwitchedOff(): void
    {
        $saved = $this->generateAttribute(
            ['code' => 'probe', 'input' => 'select', 'options' => ['A'], 'filterable' => 0]
        );

        self::assertFalse((bool) $saved->getIsFilterable());
    }

    public function testSortAndPositionAreApplied(): void
    {
        $saved = $this->generateAttribute(
            ['code' => 'probe', 'input' => 'select', 'options' => ['A'], 'used_for_sort_by' => true, 'position' => 7]
        );

        self::assertTrue((bool) $saved->getUsedForSortBy());
        self::assertSame(7, (int) $saved->getPosition());
    }

    public function testSortAndPositionDefaultToOff(): void
    {
        $saved = $this->generateAttribute(['code' => 'probe', 'input' => 'select', 'options' => ['A']]);

        self::assertFalse((bool) $saved->getUsedForSortBy());
        self::assertSame(0, (int) $saved->getPosition());
    }

    public function testExistingAttributeIsOnlyRepositionedWhenAsked(): void
    {
        $untouched = $this->existingAttribute();
        $untouched->setPosition(1);
        $this->generateAttribute(['code' => 'price', 'input' => 'price', 'position' => 27], $untouched);
        self::assertSame(1, (int) $untouched->getPosition());

        $moved = $this->existingAttribute();
        $moved->setPosition(1);
        $this->generateAttribute(['code' => 'price', 'input' => 'price', 'position' => 27, 'reposition' => true], $moved);
        self::assertSame(27, (int) $moved->getPosition());
    }

    public function testBooleanHasNoOptions(): void
    {
        $saved = $this->generateAttribute(['code' => 'vegan', 'input' => 'boolean', 'options' => ['x']]);

        self::assertNull($saved->getOptions());
    }

    public function testMultiselectKeepsItsOptions(): void
    {
        $saved = $this->generateAttribute(['code' => 'tags', 'input' => 'multiselect', 'options' => ['A', 'B']]);

        self::assertSame(['A', 'B'], array_map(fn (DataObject $o) => $o->getLabel(), $saved->getOptions()));
    }

    public function testUnknownInputFailsLoudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('probe');

        $this->generateAttribute(['code' => 'probe', 'input' => 'slider']);
    }

    public function testDeclaredVisualSwatchWithNonHexValueFailsLoudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('shade');

        $this->generateAttribute([
            'code' => 'shade',
            'input' => 'select',
            'swatch_input_type' => 'visual',
            'options' => [['label' => 'Red', 'swatch' => 'red']],
        ]);
    }

    private function existingAttribute(): Attribute
    {
        return new class () extends Attribute {
            public function __construct()
            {
            }
        };
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function generateAttribute(array $definition, ?Attribute $existing = null): Attribute
    {
        $double = new class () extends Attribute {
            public function __construct()
            {
            }

            public function setOptions(?array $options = null)
            {
                return $this->setData('options', $options);
            }

            public function getOptions()
            {
                return $this->getData('options');
            }
        };
        $attribute = $double;
        $repository = $this->createStub(ProductAttributeRepositoryInterface::class);
        if ($existing === null) {
            $repository->method('get')->willThrowException(new NoSuchEntityException());
        } else {
            $repository->method('get')->willReturn($existing);
        }
        $repository->method('save')->willReturnCallback(fn (Attribute $saved) => $saved);

        $attributeFactory = $this->createStub(ProductAttributeInterfaceFactory::class);
        $attributeFactory->method('create')->willReturn($attribute);
        $optionFactory = $this->createStub(AttributeOptionInterfaceFactory::class);
        $optionFactory->method('create')->willReturnCallback(fn () => new DataObject());
        $labelFactory = $this->createStub(AttributeOptionLabelInterfaceFactory::class);
        $labelFactory->method('create')->willReturnCallback(fn () => new DataObject());

        $entityType = $this->createStub(Type::class);
        $entityType->method('getId')->willReturn(4);
        $eavConfig = $this->createStub(EavConfig::class);
        $eavConfig->method('getEntityType')->willReturn($entityType);

        $generator = new SchemaGenerator(
            $repository,
            $attributeFactory,
            $optionFactory,
            $labelFactory,
            $this->createStub(AttributeSetFactory::class),
            $this->createStub(AttributeSetRepositoryInterface::class),
            $this->createStub(AttributeManagementInterface::class),
            $eavConfig,
            $this->createStub(EntityTracker::class)
        );
        $generator->generate($this->context(['definitions' => [$definition]]), new NullOutput());

        return $existing ?? $attribute;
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
        $profile = new Profile(['code' => 'beauty', 'attributes' => $attributes + ['definitions' => []]]);

        return new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
    }
}

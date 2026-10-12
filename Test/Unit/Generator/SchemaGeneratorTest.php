<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\Data\ProductAttributeInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Api\AttributeGroupRepositoryInterface;
use Magento\Eav\Api\AttributeManagementInterface;
use Magento\Eav\Api\AttributeSetRepositoryInterface;
use Magento\Eav\Api\Data\AttributeGroupInterface;
use Magento\Eav\Api\Data\AttributeGroupInterfaceFactory;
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
use Siteation\Seed\Model\Schema\SetLayout;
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

    /** @var array<int, array{string, int}> group name and id per created group */
    private array $createdGroups = [];

    /** @var array<int, array{int, string}> group id and attribute code per assignment */
    private array $assignedGroups = [];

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

    public function testCreatesDeclaredGroupsInOrderAndAssignsTheirAttributesThere(): void
    {
        $this->generator()->generate($this->context([
            'sets' => [[
                'name' => 'Tools',
                'attributes' => ['brand'],
                'group' => 'Ignored',
                'groups' => [
                    ['name' => 'Measurements & performance', 'attributes' => ['length_mm', 'voltage']],
                    ['name' => 'product details', 'attributes' => ['material']],
                    ['name' => 'Power', 'attributes' => ['battery']],
                ],
            ]],
        ]), new NullOutput());

        self::assertSame([['Measurements & performance', 31], ['Power', 32]], $this->createdGroups);
        self::assertSame(
            [[7, 'brand'], [31, 'length_mm'], [31, 'voltage'], [7, 'material'], [32, 'battery']],
            $this->assignedGroups
        );
        self::assertSame([
            [EntityTracker::TYPE_ATTRIBUTE_SET, '101', 'Tools'],
            [EntityTracker::TYPE_ATTRIBUTE_GROUP, '31', 'Tools/Measurements & performance'],
            [EntityTracker::TYPE_ATTRIBUTE_GROUP, '32', 'Tools/Power'],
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
        $this->generator(['Skincare' => '90'], $this->layout(['product details' => 7], ['brand' => 7]))->generate($this->context([
            'sets' => [
                ['name' => 'Skincare', 'attributes' => ['brand']],
                ['name' => 'Fragrance', 'attributes' => ['brand']],
            ],
        ]), new NullOutput());

        self::assertSame([['Fragrance', 101]], $this->created);
        self::assertSame([[101, 'brand']], $this->assigned);
    }

    public function testReseedAddsMissingGroupsToATrackedSetAndMovesSeedPlacedAttributes(): void
    {
        $layout = $this->layout(['product details' => 7], ['power' => 7, 'weight' => 7, 'sku' => 7]);
        $this->generator(['Tools' => '18'], $layout)->generate($this->context([
            'sets' => [[
                'name' => 'Tools',
                'attributes' => [],
                'groups' => [
                    ['name' => 'Measurements', 'attributes' => ['weight']],
                    ['name' => 'Power', 'attributes' => ['power']],
                ],
            ]],
        ]), new NullOutput());

        self::assertSame([], $this->created);
        self::assertSame([['Measurements', 31], ['Power', 32]], $this->createdGroups);
        self::assertSame([[31, 'weight'], [32, 'power']], $this->assignedGroups);
        self::assertSame(
            [
                [EntityTracker::TYPE_ATTRIBUTE_GROUP, '31', 'Tools/Measurements'],
                [EntityTracker::TYPE_ATTRIBUTE_GROUP, '32', 'Tools/Power'],
            ],
            $this->tracked
        );
    }

    public function testReseedLeavesAnAttributeTheMerchantMovedToAnotherGroup(): void
    {
        $layout = $this->layout(['product details' => 7, 'mine' => 50], ['weight' => 50, 'power' => 7]);
        $this->generator(['Tools' => '18'], $layout)->generate($this->context([
            'sets' => [[
                'name' => 'Tools',
                'groups' => [['name' => 'Measurements', 'attributes' => ['weight', 'power']]],
            ]],
        ]), new NullOutput());

        self::assertSame([[31, 'power']], $this->assignedGroups);
    }

    public function testReseedReusesAnExistingGroupOfTheSameNameAndNeverRemovesOthers(): void
    {
        $layout = $this->layout(['product details' => 7, 'measurements' => 44, 'mine' => 50], ['weight' => 7]);
        $this->generator(['Tools' => '18'], $layout)->generate($this->context([
            'sets' => [[
                'name' => 'Tools',
                'groups' => [['name' => 'Measurements', 'attributes' => ['weight']]],
            ]],
        ]), new NullOutput());

        self::assertSame([], $this->createdGroups);
        self::assertSame([], $this->tracked);
        self::assertSame([[44, 'weight']], $this->assignedGroups);
    }

    public function testReseedOfAnAlreadyReconciledSetChangesNothing(): void
    {
        $layout = $this->layout(['product details' => 7, 'measurements' => 44], ['weight' => 44]);
        $this->generator(['Tools' => '18'], $layout)->generate($this->context([
            'sets' => [[
                'name' => 'Tools',
                'groups' => [['name' => 'Measurements', 'attributes' => ['weight']]],
            ]],
        ]), new NullOutput());

        self::assertSame([], $this->createdGroups);
        self::assertSame([], $this->assignedGroups);
    }

    public function testReseedAssignsDeclaredDefaultGroupAttributesOnlyWhenTheSetLacksThem(): void
    {
        $layout = $this->layout(['product details' => 7], ['brand' => 50]);
        $this->generator(['Tools' => '18'], $layout)->generate($this->context([
            'sets' => [['name' => 'Tools', 'attributes' => ['brand', 'color']]],
        ]), new NullOutput());

        self::assertSame([[7, 'color']], $this->assignedGroups);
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

    public function testExistingAttributeGainsRequestedFlagsAndKeepsOthers(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('select');
        $existing->setUsedForSortBy(0);
        $existing->setIsFilterable(0);
        $existing->setIsComparable(true);
        $this->generateAttribute(
            ['code' => 'weight_kg', 'input' => 'select', 'used_for_sort_by' => true, 'filterable' => 1],
            $existing
        );

        self::assertTrue((bool) $existing->getUsedForSortBy());
        self::assertSame(1, (int) $existing->getIsFilterable());
        self::assertTrue((bool) $existing->getIsComparable());
    }

    public function testExistingAttributeNeverLosesAFlagTheProfileTurnsOff(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('select');
        $existing->setUsedForSortBy(1);
        $existing->setIsFilterable(2);
        $this->generateAttribute(
            ['code' => 'weight_kg', 'input' => 'select', 'used_for_sort_by' => false, 'filterable' => 0],
            $existing
        );

        self::assertTrue((bool) $existing->getUsedForSortBy());
        self::assertSame(2, (int) $existing->getIsFilterable());
    }

    public function testExtendAddsOnlyMissingOptionsWithTheirSwatchesAndTracksThem(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('select');
        $existing->setData('additional_data', '{"swatch_input_type":"visual"}');
        $added = [];
        $options = $this->optionManagement(['Black', 'Red'], $added);

        $this->generateAttribute([
            'code' => 'color',
            'input' => 'select',
            'extend' => true,
            'swatch_input_type' => 'visual',
            'options' => [
                ['label' => 'black', 'swatch' => '#000000'],
                ['label' => 'Teal', 'swatch' => '#008080'],
                ['label' => 'Rose Gold', 'swatch' => '#b76e79'],
            ],
        ], $existing, $options, $this->trackingStub());

        self::assertSame([['Teal', '#008080', 2], ['Rose Gold', '#b76e79', 3]], $added);
        self::assertSame([
            [EntityTracker::TYPE_ATTRIBUTE_OPTION, '501', 'color/Teal'],
            [EntityTracker::TYPE_ATTRIBUTE_OPTION, '502', 'color/Rose Gold'],
        ], $this->tracked);
    }

    public function testExtendConvertsAPlainDropdownToVisualSwatchesAndTracksTheConversion(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('select');
        $added = [];

        $this->generateAttribute([
            'code' => 'color',
            'extend' => true,
            'swatch_input_type' => 'visual',
            'options' => [['label' => 'Teal', 'swatch' => '#008080']],
        ], $existing, $this->optionManagement([], $added), $this->trackingStub());

        self::assertSame('visual', json_decode($existing->getData('additional_data'), true)['swatch_input_type']);
        self::assertSame([
            [EntityTracker::TYPE_ATTRIBUTE_SWATCH, 'color', 'color'],
            [EntityTracker::TYPE_ATTRIBUTE_OPTION, '501', 'color/Teal'],
        ], $this->tracked);
    }

    public function testExtendKeepsAnExistingVisualSwatchAttributeUnconverted(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('select');
        $existing->setData('additional_data', '{"swatch_input_type":"visual"}');
        $added = [];

        $this->generateAttribute([
            'code' => 'color',
            'extend' => true,
            'swatch_input_type' => 'visual',
            'options' => [['label' => 'Teal', 'swatch' => '#008080']],
        ], $existing, $this->optionManagement([], $added), $this->trackingStub());

        self::assertSame([[EntityTracker::TYPE_ATTRIBUTE_OPTION, '501', 'color/Teal']], $this->tracked);
    }

    public function testExtendRefusesToTurnATextSwatchIntoAVisualOne(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('select');
        $existing->setData('additional_data', '{"swatch_input_type":"text"}');

        $this->expectException(\InvalidArgumentException::class);
        $this->generateAttribute([
            'code' => 'color',
            'extend' => true,
            'swatch_input_type' => 'visual',
            'options' => [['label' => 'Teal', 'swatch' => '#008080']],
        ], $existing);
    }

    public function testExistingAttributeGainsNoOptionsWithoutExtend(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('select');
        $added = [];

        $this->generateAttribute(
            ['code' => 'color', 'options' => [['label' => 'Teal', 'swatch' => '#008080']]],
            $existing,
            $this->optionManagement([], $added),
            $this->trackingStub()
        );

        self::assertSame([], $added);
        self::assertSame([], $this->tracked);
    }

    public function testExtendSkipsAnAttributeThatHasNoOptions(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('text');
        $added = [];

        $this->generateAttribute(
            ['code' => 'name', 'extend' => true, 'options' => ['Teal']],
            $existing,
            $this->optionManagement([], $added)
        );

        self::assertSame([], $added);
        self::assertSame([], $this->tracked);
    }

    public function testExtendReusesAnExistingMultiselectDeclaredAsSelect(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('multiselect');
        $added = [];

        $this->generateAttribute([
            'code' => 'material',
            'input' => 'select',
            'extend' => true,
            'swatch_input_type' => 'visual',
            'options' => [['label' => 'Leather', 'swatch' => '#8b4513']],
        ], $existing, $this->optionManagement(['Cotton'], $added), $this->trackingStub());

        self::assertSame([['Leather', '#8b4513', 1]], $added);
        self::assertSame([[EntityTracker::TYPE_ATTRIBUTE_OPTION, '501', 'material/Leather']], $this->tracked);
        self::assertNull($existing->getData('additional_data'));
    }

    public function testExtendRefusesNonHexVisualSwatches(): void
    {
        $existing = $this->existingAttribute();
        $existing->setFrontendInput('select');

        $this->expectException(\InvalidArgumentException::class);
        $this->generateAttribute([
            'code' => 'color',
            'extend' => true,
            'swatch_input_type' => 'visual',
            'options' => [['label' => 'Teal', 'swatch' => 'teal']],
        ], $existing);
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

    /**
     * @param string[] $labels admin labels the attribute already has
     * @param array<int, array{string, string, int}> $added label, swatch value and sort order per added option
     * @return ProductAttributeOptionManagementInterface
     */
    private function optionManagement(array $labels, array &$added): ProductAttributeOptionManagementInterface
    {
        $management = $this->createStub(ProductAttributeOptionManagementInterface::class);
        $management->method('getItems')->willReturn(
            array_map(static fn (string $label): DataObject => new DataObject(['label' => $label]), $labels)
        );
        $nextId = 501;
        $management->method('add')->willReturnCallback(
            function (string $code, DataObject $option) use (&$added, &$nextId): string {
                $added[] = [$option->getLabel(), $option->getValue(), $option->getSortOrder()];
                return (string) $nextId++;
            }
        );

        return $management;
    }

    /** @return EntityTracker */
    private function trackingStub(): EntityTracker
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key): void {
                $this->tracked[] = [$type, $id, $key];
            }
        );

        return $tracker;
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
    private function generateAttribute(
        array $definition,
        ?Attribute $existing = null,
        ?ProductAttributeOptionManagementInterface $optionManagement = null,
        ?EntityTracker $tracker = null
    ): Attribute {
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
            $tracker ?? $this->createStub(EntityTracker::class),
            $optionManagement ?? $this->createStub(ProductAttributeOptionManagementInterface::class),
            $this->createStub(AttributeGroupInterfaceFactory::class),
            $this->createStub(AttributeGroupRepositoryInterface::class),
            $this->createStub(SetLayout::class)
        );
        $generator->generate($this->context(['definitions' => [$definition]]), new NullOutput());

        return $existing ?? $attribute;
    }

    /**
     * @param array<string, string> $alreadyTracked set name to entity id from an earlier run
     */
    private function generator(array $alreadyTracked = [], ?SetLayout $layout = null): SchemaGenerator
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
            $set->method('getData')->willReturnCallback(
                fn (string $key = ''): mixed => $key === 'groups'
                    ? [new DataObject(['attribute_group_name' => 'Product Details', 'attribute_group_id' => 7])]
                    : null
            );

            return $set;
        });
        $setRepository = $this->createStub(AttributeSetRepositoryInterface::class);
        $setRepository->method('save')->willReturnArgument(0);

        $management = $this->createStub(AttributeManagementInterface::class);
        $management->method('assign')->willReturnCallback(
            function (string $entity, int $setId, int $groupId, string $code): int {
                $this->assigned[] = [$setId, $code];
                $this->assignedGroups[] = [$groupId, $code];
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

        $nextGroupId = 31;
        $groupFactory = $this->createStub(AttributeGroupInterfaceFactory::class);
        $groupFactory->method('create')->willReturnCallback(function () use (&$nextGroupId): AttributeGroupInterface {
            $id = $nextGroupId++;
            $name = '';
            $group = $this->createStub(AttributeGroupInterface::class);
            $group->method('setAttributeGroupName')->willReturnCallback(
                function (string $value) use (&$name, $group): AttributeGroupInterface {
                    $name = $value;
                    return $group;
                }
            );
            $group->method('getAttributeGroupName')->willReturnCallback(function () use (&$name): string {
                return $name;
            });
            $group->method('getAttributeGroupId')->willReturn((string) $id);

            return $group;
        });
        $groupRepository = $this->createStub(AttributeGroupRepositoryInterface::class);
        $groupRepository->method('save')->willReturnCallback(
            function (AttributeGroupInterface $group): AttributeGroupInterface {
                $this->createdGroups[] = [$group->getAttributeGroupName(), (int) $group->getAttributeGroupId()];
                return $group;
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
            $tracker,
            $this->createStub(ProductAttributeOptionManagementInterface::class),
            $groupFactory,
            $groupRepository,
            $layout ?? $this->createStub(SetLayout::class)
        );
    }

    /**
     * @param array<string, int> $groups group id by lower-cased name
     * @param array<string, int> $placement group id by attribute code
     */
    private function layout(array $groups, array $placement, int $defaultGroupId = 7): SetLayout
    {
        $layout = $this->createStub(SetLayout::class);
        $layout->method('groupIds')->willReturn($groups);
        $layout->method('defaultGroupId')->willReturn($defaultGroupId);
        $layout->method('placement')->willReturn($placement);

        return $layout;
    }

    /** @param array<string, mixed> $attributes */
    private function context(array $attributes): RunContext
    {
        $profile = new Profile(['code' => 'beauty', 'attributes' => $attributes + ['definitions' => []]]);

        return new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
    }
}

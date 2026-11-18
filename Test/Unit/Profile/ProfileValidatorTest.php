<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Profile;

use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Profile\ProfileValidator;

class ProfileValidatorTest extends TestCase
{
    private const SETS = [
        ['name' => 'Skincare', 'attributes' => ['brand']],
        ['name' => 'Fragrance', 'attributes' => ['brand']],
    ];

    public function testProductsMayNameAnyListedSet(): void
    {
        self::assertSame([], $this->validate(['sets' => self::SETS], 'Fragrance'));
    }

    public function testRefusesProductSetOutsideTheList(): void
    {
        self::assertSame(
            ['products.attribute_set "Hair Care" does not match an attribute set defined in attributes.json ("Skincare", "Fragrance").'],
            $this->validate(['sets' => self::SETS], 'Hair Care')
        );
    }

    public function testSingleSetShapeIsUnchanged(): void
    {
        self::assertSame([], $this->validate(['set' => self::SETS[0]], 'Skincare'));
        self::assertCount(1, $this->validate(['set' => self::SETS[0]], 'Fragrance'));
    }

    public function testRefusesBothShapesAtOnce(): void
    {
        self::assertSame(
            ['attributes.json declares both "set" and "sets"; use one.'],
            $this->validate(['set' => self::SETS[0], 'sets' => self::SETS], 'Skincare')
        );
    }

    public function testRefusesDuplicateAndNamelessSets(): void
    {
        self::assertSame([
            'Attribute set "Skincare" is declared twice in attributes.json.',
            'An attribute set in attributes.json has no "name".',
        ], $this->validate(['sets' => [self::SETS[0], self::SETS[0], ['attributes' => []]]], 'Skincare'));
    }

    public function testAcceptsNamedGroups(): void
    {
        $set = ['name' => 'Tools', 'attributes' => ['brand'], 'groups' => [
            ['name' => 'Power', 'attributes' => ['voltage']],
            ['name' => 'Measurements', 'attributes' => ['length_mm']],
        ]];

        self::assertSame([], $this->validate(['sets' => [$set]], 'Tools'));
    }

    public function testRefusesNamelessDuplicateGroupsAndAttributesPlacedTwice(): void
    {
        $set = ['name' => 'Tools', 'attributes' => ['brand'], 'groups' => [
            ['name' => 'Power', 'attributes' => ['voltage', 'brand']],
            ['name' => 'power', 'attributes' => ['voltage']],
            ['attributes' => []],
        ]];

        self::assertSame([
            'Attribute set "Tools" places "brand" in more than one group.',
            'Attribute set "Tools" declares group "power" twice.',
            'Attribute set "Tools" places "voltage" in more than one group.',
            'Attribute set "Tools" has a group without a "name".',
        ], $this->validate(['sets' => [$set]], 'Tools'));
    }

    public function testAcceptsCategoryAttributeWhitelist(): void
    {
        self::assertSame([], $this->validateCategories(['nebula_menu_label'], [['name' => 'Face', 'url_key' => 'face', 'nebula_menu_label' => 'Face']]));
    }

    public function testRefusesBadCategoryAttributeWhitelist(): void
    {
        self::assertSame(
            [
                '"category_attributes" holds an entry that is not an attribute code.',
                '"category_attributes" lists "url_key", which categories.json already sets itself.',
            ],
            $this->validateCategories(['Bad Code', 'url_key'], [['name' => 'Face', 'url_key' => 'face']])
        );
        self::assertSame(
            ['"category_attributes" must be a list of attribute codes.'],
            $this->validateCategories('nebula_menu_label', [['name' => 'Face', 'url_key' => 'face']])
        );
    }

    public function testRefusesNonScalarWhitelistedValue(): void
    {
        self::assertSame(
            ['Category at "/face" gives "nebula_menu_label" a value that is not a string, number or boolean.'],
            $this->validateCategories(['nebula_menu_label'], [['name' => 'Face', 'url_key' => 'face', 'nebula_menu_label' => ['x']]])
        );
    }

    /**
     * @param array<string, mixed> $attributes
     * @return string[]
     */
    private function validate(array $attributes, string $productSet): array
    {
        return (new ProfileValidator())->validate(new Profile([
            'code' => 'beauty',
            'categories' => [['name' => 'Face', 'url_key' => 'face']],
            'attributes' => $attributes,
            'products' => ['per_category' => 1, 'attribute_set' => $productSet],
        ]));
    }

    public function testValidatesPerCustomerOrders(): void
    {
        self::assertSame([], $this->validateOrders(['per_customer' => ['min' => 1, 'max' => 3]]));
        self::assertCount(1, $this->validateOrders(['per_customer' => ['min' => 4, 'max' => 3]]));
        self::assertCount(1, $this->validateOrders(['per_customer' => ['min' => '1', 'max' => 3]]));
        self::assertCount(1, $this->validateOrders(['per_customer' => ['min' => 1]]));
    }

    /**
     * @param array<string, mixed> $orders
     * @return string[]
     */
    private function validateOrders(array $orders): array
    {
        return (new ProfileValidator())->validate(new Profile([
            'code' => 'beauty',
            'categories' => [['name' => 'Face', 'url_key' => 'face']],
            'orders' => $orders,
        ]));
    }

    /**
     * @param mixed $whitelist
     * @param array<int, array<string, mixed>> $categories
     * @return string[]
     */
    private function validateCategories(mixed $whitelist, array $categories): array
    {
        return (new ProfileValidator())->validate(new Profile([
            'code' => 'beauty',
            'categories' => $categories,
            'category_attributes' => $whitelist,
        ]));
    }
}

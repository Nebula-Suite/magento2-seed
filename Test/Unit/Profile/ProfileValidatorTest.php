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

    public function testAcceptsExtraViewsWithPerViewBlocks(): void
    {
        self::assertSame([], $this->validateViews(
            [['code' => 'nl', 'name' => 'Nederlands', 'locale' => 'nl_NL'], ['code' => 'harbour', 'locale' => 'en_IE', 'sort_order' => 40]],
            ['skin' => 'sample', 'views' => ['harbour' => ['skin' => 'harbour', 'config' => ['a/b/c' => '1']]]],
            ['values' => [], 'views' => ['nl' => ['general/store_information/name' => 'Winkel']]]
        ));
    }

    public function testRefusesDuplicateReservedAndMalformedViews(): void
    {
        $errors = $this->validateViews([
            ['code' => 'nl', 'locale' => 'nl_NL'],
            ['code' => 'nl', 'locale' => 'nl_NL'],
            ['code' => 'admin', 'locale' => 'en_IE'],
            ['code' => 'default', 'locale' => 'en_IE'],
            ['code' => 'beauty', 'locale' => 'en_IE'],
            ['code' => 'De', 'locale' => 'de'],
            ['code' => 'pl', 'locale' => 'pl_PL', 'skin' => 'x'],
        ]);

        self::assertCount(7, $errors);
        self::assertStringContainsString('"nl" is used more than once', implode("\n", $errors));
        self::assertStringContainsString('"admin" is reserved', implode("\n", $errors));
        self::assertStringContainsString('"default" is reserved', implode("\n", $errors));
        self::assertStringContainsString('"beauty" is the profile code', implode("\n", $errors));
        self::assertStringContainsString('unknown key "skin"', implode("\n", $errors));
    }

    public function testRefusesPerViewBlocksForUndeclaredViews(): void
    {
        $errors = $this->validateViews(
            [['code' => 'nl', 'locale' => 'nl_NL']],
            ['views' => ['de' => ['skin' => 'sample'], 'nl' => ['skin' => '']]],
            ['views' => ['pl' => ['a/b/c' => '1']]]
        );

        self::assertSame([
            'activation.json views.de names no view declared in store.json "views".',
            'activation.json views.nl "skin" must be a non-empty skin key.',
            'config.json views.pl names no view declared in store.json "views".',
        ], $errors);
    }

    public function testRefusesViewsOutsideTheDefaultShape(): void
    {
        $errors = (new ProfileValidator())->validate(new Profile([
            'code' => 'beauty',
            'categories' => [['name' => 'Face', 'url_key' => 'face']],
            'store' => ['view_code' => 'beauty', 'views' => [['code' => 'nl', 'locale' => 'nl_NL']]],
        ]));

        self::assertSame(['store.views needs "default": true; a topology lists its views under each group.'], $errors);
    }

    /**
     * @param array<int, array<string, mixed>> $views
     * @param array<string, mixed>|null $activation
     * @param array<string, mixed>|null $config
     * @return string[]
     */
    private function validateViews(array $views, ?array $activation = null, ?array $config = null): array
    {
        return (new ProfileValidator())->validate(new Profile(array_filter([
            'code' => 'beauty',
            'categories' => [['name' => 'Face', 'url_key' => 'face']],
            'store' => ['default' => true, 'locale' => 'en_IE', 'views' => $views],
            'activation' => $activation,
            'config' => $config,
        ], static fn (mixed $value): bool => $value !== null)));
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

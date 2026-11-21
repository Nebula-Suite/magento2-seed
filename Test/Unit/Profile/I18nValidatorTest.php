<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Profile;

use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Profile\I18nValidator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Test\Unit\TempDir;

class I18nValidatorTest extends TestCase
{
    use TempDir;

    public function testAcceptsTranslationsOfDeclaredThings(): void
    {
        self::assertSame([], $this->validate(['nl_NL' => [
            'products' => ['SKU-1' => ['name' => 'Lamp', 'description' => '<p>Een <b>mooie</b> lamp, 100%</p>']],
            'categories' => ['living' => ['name' => 'Wonen'], 'women/shoes' => ['name' => 'Schoenen']],
            'attributes' => ['material' => ['label' => 'Materiaal', 'options' => ['Oak' => 'Eiken']]],
        ]]));
    }

    public function testRejectsKeysThatNameNothingDeclared(): void
    {
        self::assertSame([
            'i18n/fr_FR.json: locale "fr_FR" is not the locale of a declared store view (en_IE, nl_NL).',
            'i18n/fr_FR.json: product "NOPE" is not a SKU in the declared products file.',
            'i18n/fr_FR.json categories: "kids" is not a category url_key or path in the profile.',
            'i18n/fr_FR.json: attribute "colour" is not declared in attributes.json.',
            'i18n/fr_FR.json: option "Elm" is not an option of attribute "material" in attributes.json.',
        ], $this->validate(['fr_FR' => [
            'products' => ['NOPE' => ['name' => 'X']],
            'categories' => ['kids' => ['name' => 'X']],
            'attributes' => ['colour' => [], 'material' => ['options' => ['Elm' => 'X']]],
        ]]));
    }

    public function testNamesThePathFormForAnAmbiguousUrlKey(): void
    {
        self::assertSame(
            ['i18n/nl_NL.json categories: url_key "shoes" is used by more than one category; key it by its path ("women/shoes", "men/shoes").'],
            $this->validate(['nl_NL' => ['categories' => ['shoes' => ['name' => 'Schoenen']]]])
        );
    }

    public function testRejectsBrokenMarkupPlaceholdersAndUnknownFields(): void
    {
        self::assertSame([
            'i18n/nl_NL.json products.SKU-1.description has different HTML tags than the source.',
            'i18n/nl_NL.json products.SKU-1.short_description has a different number of % placeholders than the source.',
            'i18n/nl_NL.json products.SKU-1: "price" is not a translatable field (name, short_description, description, meta_title, meta_description, url_key).',
        ], $this->validate(['nl_NL' => ['products' => ['SKU-1' => [
            'description' => '<p>Een mooie lamp, 100%',
            'short_description' => 'Kort',
            'price' => '1',
        ]]]]));
    }

    public function testRejectsCmsTranslationsThatDropAWidget(): void
    {
        $errors = (new I18nValidator())->validate(new Profile([
            'code' => 'qa',
            'store' => ['default' => true, 'locale' => 'en_IE'],
            'cms' => ['blocks' => [[
                'identifier' => 'hero',
                'content' => '<p>Hi</p>{{widget type="X" id="1"}}',
                'translations' => ['nl_NL' => ['content' => '<p>Hoi</p>']],
            ]]],
        ]));
        self::assertSame(['cms.json blocks "hero" translation nl_NL has different widget directives than the source.'], $errors);
    }

    /**
     * @param array<string, mixed> $files
     * @return string[]
     */
    private function validate(array $files): array
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/products.csv', "sku,store_view_code,name,description,short_description\n"
            . "SKU-1,,Lamp,\"<p>A <b>fine</b> lamp, 100%</p>\",Short 5%\nSKU-1,nl,Lamp NL,,\n");

        return (new I18nValidator())->validate(new Profile([
            'code' => 'qa',
            'store' => ['default' => true, 'locale' => 'en_IE', 'views' => [['code' => 'nl', 'locale' => 'nl_NL']]],
            'categories' => [
                ['name' => 'Living', 'url_key' => 'living'],
                ['name' => 'Women', 'url_key' => 'women', 'children' => [['name' => 'Shoes', 'url_key' => 'shoes']]],
                ['name' => 'Men', 'url_key' => 'men', 'children' => [['name' => 'Shoes', 'url_key' => 'shoes']]],
            ],
            'attributes' => ['definitions' => [['code' => 'material', 'input' => 'select', 'options' => ['Oak', ['label' => 'Pine']]]]],
            'products' => ['mode' => 'declared', 'file' => 'products.csv'],
            'i18n' => $files,
        ], $dir));
    }
}

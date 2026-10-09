<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Catalog;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Event\ManagerInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Catalog\BulkProductImporter;
use Siteation\Seed\Model\Catalog\DeclaredProductImporter;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Profile\ProfileValidator;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;

class BulkProductImporterTest extends TestCase
{
    private const CONFIG = [
        'mode' => 'bulk',
        'count' => 10,
        'attribute_set' => 'Bench',
        'select_attributes' => ['bench_brand'],
        'multiselect_attributes' => ['bench_tag'],
        'multiselect_max' => 3,
        'second_category_share' => 0.2,
        'large_category' => ['url_key' => 'big', 'share' => 0.5],
    ];

    public function testRowsAreDeterministicAndCarryTheDeclaredValues(): void
    {
        $first = iterator_to_array($this->importer()->rows($this->context(), self::CONFIG, 200, 'Root'), false);
        $second = iterator_to_array($this->importer()->rows($this->context(), self::CONFIG, 200, 'Root'), false);

        $this->assertSame($first, $second);
        $this->assertCount(200, $first);
        $this->assertSame('sd-bench-000001', $first[0]['sku']);
        $this->assertSame('sd-bench-000200', $first[199]['sku']);
        $this->assertCount(200, array_unique(array_column($first, 'url_key')));

        foreach ($first as $row) {
            $this->assertContains($row['bench_brand'], ['Acme', 'Globex', 'Initech']);
            $tags = explode(',', $row['bench_tag']);
            $this->assertLessThanOrEqual(3, count($tags));
            $this->assertSame($tags, array_values(array_unique($tags)));
            $this->assertEmpty(array_diff($tags, ['a', 'b', 'c', 'd', 'e']));
            $this->assertStringStartsWith('Root/', $row['categories']);
        }
    }

    public function testLargeCategoryTakesItsShare(): void
    {
        $rows = iterator_to_array($this->importer()->rows($this->context(), self::CONFIG, 2000, 'Root'), false);
        $inBig = count(array_filter(
            $rows,
            static fn (array $row): bool => str_starts_with($row['categories'], 'Root/Group/Big')
        ));

        $this->assertEqualsWithDelta(1000, $inBig, 150);
    }

    public function testHeaderListsTheAttributeColumns(): void
    {
        $header = $this->importer()->header(self::CONFIG);

        $this->assertSame(['bench_brand', 'bench_tag'], array_slice($header, -2));
        $this->assertContains('categories', $header);
    }

    public function testValidatorRejectsUndeclaredAttributesAndUnknownAnchor(): void
    {
        $data = $this->profileData();
        $data['products']['multiselect_attributes'] = ['nope'];
        $data['products']['large_category']['url_key'] = 'missing';

        $errors = (new ProfileValidator())->validate(new Profile($data));

        $this->assertNotEmpty(array_filter($errors, static fn (string $e): bool => str_contains($e, '"nope"')));
        $this->assertNotEmpty(array_filter($errors, static fn (string $e): bool => str_contains($e, '"missing"')));
    }

    public function testValidatorAcceptsAWellFormedBulkProfile(): void
    {
        $this->assertSame([], (new ProfileValidator())->validate(new Profile($this->profileData())));
    }

    private function importer(): BulkProductImporter
    {
        return new BulkProductImporter(
            $this->createStub(DeclaredProductImporter::class),
            $this->createStub(CategoryRepositoryInterface::class),
            $this->createStub(DirectoryList::class),
            $this->createStub(ManagerInterface::class)
        );
    }

    private function context(): RunContext
    {
        return new RunContext('run-1', 1, new Profile($this->profileData()), '2026-01-01', new SeededRandom(1));
    }

    /** @return array<string, mixed> */
    private function profileData(): array
    {
        return [
            'code' => 'bench',
            'store' => ['root_category_name' => 'Root', 'view_code' => 'bench'],
            'categories' => [[
                'name' => 'Group',
                'url_key' => 'group',
                'children' => [
                    ['name' => 'Big', 'url_key' => 'big'],
                    ['name' => 'Small', 'url_key' => 'small'],
                    ['name' => 'Tiny', 'url_key' => 'tiny'],
                ],
            ]],
            'attributes' => ['definitions' => [
                ['code' => 'bench_brand', 'label' => 'Brand', 'input' => 'select', 'options' => ['Acme', 'Globex', 'Initech']],
                ['code' => 'bench_tag', 'label' => 'Tag', 'input' => 'multiselect', 'options' => ['a', 'b', 'c', 'd', 'e']],
            ]],
            'products' => self::CONFIG,
        ];
    }
}

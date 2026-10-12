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
use Siteation\Seed\Model\Tracking\EntityTracker;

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

    public function testRenamedCategoriesAreReferencedByTheirCurrentName(): void
    {
        $names = ['/group' => 'Renamed Group', '/group/big' => 'Renamed Big', '/scale/scale-acme' => 'Renamed Acme'];
        $profile = new Profile($this->profileData(true));
        $context = new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
        $rows = iterator_to_array($this->importer()->rows($context, self::CONFIG, 300, 'Root', $names), false);

        $paths = array_unique(explode(',', implode(',', array_column($rows, 'categories'))));
        $this->assertContains('Root/Renamed Group/Renamed Big', $paths);
        $this->assertContains('Root/Renamed Group/Small', $paths);
        $this->assertContains('Root/Scale/Renamed Acme', $paths);
        $this->assertNotContains('Root/Group/Big', $paths);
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

    public function testCategoryScaleCategoriesTakeProductsByAttributeValuesOnly(): void
    {
        $profile = new Profile($this->profileData(true));
        $context = new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
        $rows = iterator_to_array($this->importer()->rows($context, self::CONFIG, 300, 'Root'), false);

        $acme = $acmeA = 0;
        foreach ($rows as $row) {
            $paths = explode(',', $row['categories']);
            $isAcme = $row['bench_brand'] === 'Acme';
            $hasA = in_array('a', explode(',', $row['bench_tag']), true);
            $this->assertSame($isAcme, in_array('Root/Scale/Acme', $paths, true));
            $this->assertSame($isAcme && $hasA, in_array('Root/Scale/Acme with a', $paths, true));
            $this->assertNotEmpty(array_filter($paths, static fn (string $p): bool => str_starts_with($p, 'Root/Group/')));
            $acme += $isAcme ? 1 : 0;
            $acmeA += $isAcme && $hasA ? 1 : 0;
        }
        $this->assertGreaterThan(0, $acmeA);
        $this->assertLessThan($acme, $acmeA);
        $this->assertSame([], (new ProfileValidator())->validate($profile));
    }

    public function testValidatorRejectsAMatchOnAnUndeclaredOption(): void
    {
        $data = $this->profileData(true);
        $data['categories'][1]['children'][0]['match'] = ['bench_brand' => 'Nope'];
        $data['categories'][1]['children'][1]['match'] = ['other' => 'x'];

        $errors = (new ProfileValidator())->validate(new Profile($data));

        $this->assertCount(2, array_filter($errors, static fn (string $e): bool => str_contains($e, 'Category /scale')));
    }

    private function importer(): BulkProductImporter
    {
        return new BulkProductImporter(
            $this->createStub(DeclaredProductImporter::class),
            $this->createStub(CategoryRepositoryInterface::class),
            $this->createStub(DirectoryList::class),
            $this->createStub(ManagerInterface::class),
            $this->createStub(EntityTracker::class)
        );
    }

    private function context(): RunContext
    {
        return new RunContext('run-1', 1, new Profile($this->profileData()), '2026-01-01', new SeededRandom(1));
    }

    /**
     * @param bool $scale add a group of category-scale categories
     * @return array<string, mixed>
     */
    private function profileData(bool $scale = false): array
    {
        $categories = [[
            'name' => 'Group',
            'url_key' => 'group',
            'children' => [
                ['name' => 'Big', 'url_key' => 'big'],
                ['name' => 'Small', 'url_key' => 'small'],
                ['name' => 'Tiny', 'url_key' => 'tiny'],
            ],
        ]];
        if ($scale) {
            $categories[] = [
                'name' => 'Scale',
                'url_key' => 'scale',
                'children' => [
                    ['name' => 'Acme', 'url_key' => 'scale-acme', 'match' => ['bench_brand' => 'Acme']],
                    ['name' => 'Acme with a', 'url_key' => 'scale-acme-a', 'match' => ['bench_brand' => 'Acme', 'bench_tag' => 'a']],
                ],
            ];
        }

        return [
            'code' => 'bench',
            'store' => ['root_category_name' => 'Root', 'view_code' => 'bench'],
            'categories' => $categories,
            'attributes' => ['definitions' => [
                ['code' => 'bench_brand', 'label' => 'Brand', 'input' => 'select', 'options' => ['Acme', 'Globex', 'Initech']],
                ['code' => 'bench_tag', 'label' => 'Tag', 'input' => 'multiselect', 'options' => ['a', 'b', 'c', 'd', 'e']],
            ]],
            'products' => self::CONFIG,
        ];
    }
}

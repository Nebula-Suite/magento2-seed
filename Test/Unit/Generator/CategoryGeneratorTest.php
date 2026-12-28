<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\FlagManager;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Nebula\Seed\Model\Catalog\CategorySnapshot;
use Nebula\Seed\Model\Generator\CategoryGenerator;
use Nebula\Seed\Model\Profile\Profile;
use Nebula\Seed\Model\Random\SeededRandom;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Nebula\Seed\Test\Unit\TempDir;
use Symfony\Component\Console\Output\NullOutput;

class CategoryGeneratorTest extends TestCase
{
    use TempDir;

    private string $media;

    /** @var array<int, array<string, mixed>> data set on each created category, in save order */
    private array $saved = [];

    /** @var int saves made through the category repository, which leaves a new row on the parent's path */
    private int $repositorySaves = 0;

    private bool $appendOwnId = true;

    private bool $attributeExists = true;

    /** @var array<int, array{string, string}> tracked [type, natural key] pairs */
    private array $recorded = [];

    /** @var array<string, string> category ids by natural key the tracker already knows */
    private array $tracked = [];

    /** @var int[] ids of tracked categories deleted on the shop */
    private array $deleted = [];

    /** @var array<string, mixed> data the already tracked category holds */
    private array $existingData = [];

    /** @var array<int, array{string, mixed}> [code, value] pairs stored on tracked categories */
    private array $attributeSaves = [];

    /** @var array<string, mixed> flag data the category snapshot keeps */
    private array $flag = [];

    protected function setUp(): void
    {
        $this->media = $this->tempDir();
        $this->writeFile($this->media . '/import/seed/beauty/category/skin.webp', 'skin');
    }

    public function testMapsProfileFieldsOntoCategory(): void
    {
        $this->generate([[
            'name' => 'Skincare',
            'url_key' => 'skincare',
            'description' => 'Comforting creams.',
            'short_description' => '<p>Cleansers and serums.</p>',
            'meta_title' => 'Skincare | Beauty',
            'display_mode' => 'PRODUCTS_AND_PAGE',
            'include_in_menu' => false,
            'is_anchor' => false,
            'image' => 'category/skin.webp',
        ]]);

        $data = $this->saved[0];
        self::assertSame('Comforting creams.', $data['description']);
        self::assertSame('<p>Cleansers and serums.</p>', $data['short_description']);
        self::assertSame('Skincare | Beauty', $data['meta_title']);
        self::assertSame('PRODUCTS_AND_PAGE', $data['display_mode']);
        self::assertSame(0, $data['include_in_menu']);
        self::assertSame(0, $data['is_anchor']);
        self::assertSame('skin.webp', $data['image']);
    }

    public function testAppliesProfileSortOptions(): void
    {
        $this->generate([[
            'name' => 'Skincare',
            'url_key' => 'skincare',
            'available_sort_by' => ['position', 'name', 'price', 'net_content'],
            'default_sort_by' => 'name',
        ]]);

        self::assertSame(['position', 'name', 'price', 'net_content'], $this->saved[0]['available_sort_by']);
        self::assertSame('name', $this->saved[0]['default_sort_by']);
    }

    public function testStoresNoSortOptionsWhenProfileNamesNone(): void
    {
        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare']]);

        self::assertArrayNotHasKey('available_sort_by', $this->saved[0]);
        self::assertSame('position', $this->saved[0]['default_sort_by']);
    }

    public function testCopiesImageIntoCategoryMediaAndTracksIt(): void
    {
        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare', 'image' => 'category/skin.webp']]);

        $copy = $this->media . '/catalog/category/skin.webp';
        self::assertSame('skin', file_get_contents($copy));
        self::assertFalse(is_link($copy));
        self::assertContains([EntityTracker::TYPE_CATEGORY_IMAGE, 'catalog/category/skin.webp'], $this->recorded);
    }

    public function testKeepsAndDoesNotTrackExistingCategoryImage(): void
    {
        $this->writeFile($this->media . '/catalog/category/skin.webp', 'owner');

        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare', 'image' => 'category/skin.webp']]);

        self::assertSame('owner', file_get_contents($this->media . '/catalog/category/skin.webp'));
        self::assertNotContains([EntityTracker::TYPE_CATEGORY_IMAGE, 'catalog/category/skin.webp'], $this->recorded);
        self::assertSame('skin.webp', $this->saved[0]['image']);
    }

    public function testDefaultsToVisibleAnchorWithoutImage(): void
    {
        $this->generate([['name' => 'Plain', 'url_key' => 'plain']]);

        $data = $this->saved[0];
        self::assertSame(1, $data['include_in_menu']);
        self::assertSame(1, $data['is_anchor']);
        self::assertArrayNotHasKey('image', $data);
        self::assertArrayNotHasKey('description', $data);
    }

    public function testSavesEachCategoryOnceWithItsOwnIdInThePath(): void
    {
        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare', 'children' => [
            ['name' => 'Cleansers', 'url_key' => 'cleansers'],
        ]]]);

        self::assertCount(2, $this->saved);
        self::assertSame('1/2/10', $this->saved[0]['path']);
        self::assertSame(0, $this->repositorySaves);
    }

    public function testRefusesCategorySavedWithoutItsOwnIdInThePath(): void
    {
        $this->appendOwnId = false;

        $this->expectExceptionMessage('expected "1/2/10"');
        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare']]);
    }

    public function testRefusesImageMissingFromProfileMedia(): void
    {
        $this->expectExceptionMessage('category/gone.webp');
        $this->generate([['name' => 'Gone', 'url_key' => 'gone', 'image' => 'category/gone.webp']]);
    }

    public function testRefusesImageClimbingOutOfProfileMedia(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->generate([['name' => 'Up', 'url_key' => 'up', 'image' => '../../../app/etc/env.php']]);
    }

    public function testSetsOnlyWhitelistedCustomAttributes(): void
    {
        $this->generate(
            [['name' => 'Skincare', 'url_key' => 'skincare', 'nebula_menu_label' => 'Skin', 'other_code' => 'x']],
            ['nebula_menu_label']
        );

        self::assertSame('Skin', $this->saved[0]['nebula_menu_label']);
        self::assertArrayNotHasKey('other_code', $this->saved[0]);
    }

    public function testRefusesWhitelistedAttributeMissingOnShop(): void
    {
        $this->attributeExists = false;

        $this->expectExceptionMessage('"nebula_menu_label", which does not exist');
        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare', 'nebula_menu_label' => 'Skin']], ['nebula_menu_label']);
    }

    public function testIgnoresCustomKeysWithoutWhitelist(): void
    {
        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare', 'nebula_menu_label' => 'Skin']]);

        self::assertArrayNotHasKey('nebula_menu_label', $this->saved[0]);
    }

    public function testFillsWhitelistedAttributeOnTrackedCategoryWithoutValue(): void
    {
        $this->tracked = ['/skincare' => '7'];

        $this->generate(
            [['name' => 'Skincare', 'url_key' => 'skincare', 'nebula_menu_label' => 'Skin']],
            ['nebula_menu_label']
        );

        self::assertSame(['Skin'], $this->savesOf('nebula_menu_label'));
        self::assertSame([], $this->saved);
    }

    public function testKeepsValueSomeoneChoseOnTrackedCategory(): void
    {
        $this->tracked = ['/skincare' => '7'];
        $this->existingData = ['nebula_menu_label' => 'Mine'];

        $this->generate(
            [['name' => 'Skincare', 'url_key' => 'skincare', 'nebula_menu_label' => 'Skin']],
            ['nebula_menu_label']
        );

        self::assertSame([], $this->savesOf('nebula_menu_label'));
    }

    public function testLeavesTrackedCategoryAloneWithoutWhitelist(): void
    {
        $this->tracked = ['/skincare' => '7'];

        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare', 'nebula_menu_label' => 'Skin']]);

        self::assertSame([], $this->savesOf('nebula_menu_label'));
    }

    public function testRecordsSeededValuesOfCreatedCategory(): void
    {
        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare', 'description' => 'Creams', 'image' => 'category/skin.webp']]);

        self::assertSame([
            'name' => 'Skincare',
            'is_active' => '1',
            'include_in_menu' => '1',
            'is_anchor' => '1',
            'default_sort_by' => 'position',
            'description' => 'Creams',
            'image' => 'skin.webp',
        ], $this->flag['beauty']['/skincare']);
    }

    public function testUpdatesSeededFieldsTheMerchantLeftAlone(): void
    {
        $this->tracked = ['/skincare' => '7'];
        $this->existingData = $this->seeded(['description' => 'Creams']);
        $this->flag = ['beauty' => ['/skincare' => $this->existingData]];

        $this->generate([[
            'name' => 'Skin care',
            'url_key' => 'skincare',
            'description' => 'Creams and serums',
            'available_sort_by' => ['position', 'price'],
        ]]);

        self::assertSame(['Skin care'], $this->savesOf('name'));
        self::assertSame(['Creams and serums'], $this->savesOf('description'));
        self::assertSame(['position,price'], $this->savesOf('available_sort_by'));
        self::assertSame([], $this->savesOf('is_active'));
        self::assertSame('Skin care', $this->flag['beauty']['/skincare']['name']);
    }

    public function testRemembersSeededSortOptionsTheProfileStopsNaming(): void
    {
        $this->tracked = ['/skincare' => '7'];
        $this->existingData = $this->seeded(['available_sort_by' => 'position']);
        $this->flag = ['beauty' => ['/skincare' => $this->existingData]];

        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare']]);

        self::assertSame([], $this->savesOf('available_sort_by'));
        self::assertSame('position', $this->flag['beauty']['/skincare']['available_sort_by']);
    }

    public function testKeepsFieldsTheMerchantEdited(): void
    {
        $this->tracked = ['/skincare' => '7'];
        $this->flag = ['beauty' => ['/skincare' => $this->seeded(['description' => 'Creams'])]];
        $this->existingData = $this->seeded(['name' => 'Our skincare', 'description' => '', 'is_active' => '0']);

        $this->generate([['name' => 'Skin care', 'url_key' => 'skincare', 'description' => 'Creams and serums']]);

        self::assertSame([], $this->attributeSaves);
        self::assertSame('Skincare', $this->flag['beauty']['/skincare']['name']);
        self::assertSame('Creams', $this->flag['beauty']['/skincare']['description']);
    }

    public function testWithoutSnapshotTakesOverOnlyMatchingOrEmptyFields(): void
    {
        $this->tracked = ['/skincare' => '7'];
        $this->existingData = $this->seeded(['description' => 'Written by the merchant']);

        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare', 'description' => 'Creams', 'meta_title' => 'Skin']]);

        self::assertSame([], $this->savesOf('description'));
        self::assertSame(['Skin'], $this->savesOf('meta_title'));
        self::assertSame('Skincare', $this->flag['beauty']['/skincare']['name']);
        self::assertArrayNotHasKey('description', $this->flag['beauty']['/skincare']);
    }

    public function testCopiesChangedImageOfTrackedCategory(): void
    {
        $this->tracked = ['/skincare' => '7'];
        $this->existingData = $this->seeded(['image' => 'old.webp']);
        $this->flag = ['beauty' => ['/skincare' => $this->existingData]];

        $this->generate([['name' => 'Skincare', 'url_key' => 'skincare', 'image' => 'category/skin.webp']]);

        self::assertSame(['skin.webp'], $this->savesOf('image'));
        self::assertFileExists($this->media . '/catalog/category/skin.webp');
    }

    public function testRecreatesTrackedCategoryDeletedOnTheShop(): void
    {
        $this->tracked = ['/skincare' => '8', '/skincare/masks' => '9'];
        $this->deleted = [8, 9];
        $this->flag = ['beauty' => [
            '/skincare' => $this->seeded(['name' => 'Old skincare']),
            '/skincare/masks' => ['name' => 'Old masks'],
        ]];

        $this->generate([[
            'name' => 'Skincare',
            'url_key' => 'skincare',
            'children' => [['name' => 'Masks', 'url_key' => 'masks']],
        ]]);

        self::assertSame(['Skincare', 'Masks'], array_column($this->saved, 'name'));
        self::assertSame(10, $this->saved[1]['parent_id']);
        self::assertSame(
            [[EntityTracker::TYPE_CATEGORY, '/skincare'], [EntityTracker::TYPE_CATEGORY, '/skincare/masks']],
            $this->recorded
        );
        self::assertSame($this->seeded(), $this->flag['beauty']['/skincare']);
        self::assertSame('Masks', $this->flag['beauty']['/skincare/masks']['name']);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string> store 0 values a seed run leaves on a category named Skincare
     */
    private function seeded(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Skincare',
            'is_active' => '1',
            'include_in_menu' => '1',
            'is_anchor' => '1',
            'default_sort_by' => 'position',
        ], $overrides);
    }

    /**
     * @param string $code
     * @return array<int, mixed> values stored for the attribute on tracked categories
     */
    private function savesOf(string $code): array
    {
        return array_values(array_map(
            static fn (array $save): mixed => $save[1],
            array_filter($this->attributeSaves, static fn (array $save): bool => $save[0] === $code)
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     * @param string[] $whitelist
     */
    private function generate(array $categories, array $whitelist = []): void
    {
        $nextId = 10;
        $factory = $this->createStub(CategoryInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(fn () => $this->category());

        $parent = $this->createStub(Category::class);
        $parent->method('getPath')->willReturn('1/2');

        $repository = $this->createStub(CategoryRepositoryInterface::class);
        $repository->method('get')->willReturnCallback(function (int $id) use ($parent) {
            if (in_array($id, $this->deleted, true)) {
                throw new NoSuchEntityException();
            }

            return $id === 7 ? $this->category()->setData($this->existingData) : $parent;
        });
        $repository->method('save')->willReturnCallback(function (Category $category): Category {
            $this->repositorySaves++;

            return $category;
        });

        $resource = $this->createStub(CategoryResource::class);
        $resource->method('getAttribute')->willReturnCallback(fn () => $this->attributeExists ? new \stdClass() : false);
        $resource->method('saveAttribute')->willReturnCallback(
            function (Category $category, string $code) use ($resource): CategoryResource {
                $this->attributeSaves[] = [$code, $category->getData($code)];

                return $resource;
            }
        );
        $resource->method('save')->willReturnCallback(function (Category $category) use (&$nextId): CategoryResource {
            $category->setId($nextId++);
            if ($this->appendOwnId) {
                $category->setPath($category->getPath() . '/' . $category->getId());
            }
            $this->saved[] = $category->getData();

            return $this->createStub(CategoryResource::class);
        });

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('findEntityId')->willReturnCallback(
            fn (string $profile, string $type, string $key): ?string => $this->tracked[$key] ?? null
        );
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key): void {
                $this->recorded[] = [$type, $key];
            }
        );

        $directory = $this->createStub(WriteInterface::class);
        $directory->method('getAbsolutePath')->willReturn($this->media . '/');
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($directory);

        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $flagManager = $this->createStub(FlagManager::class);
        $flagManager->method('getFlagData')->willReturnCallback(fn (): array => $this->flag);
        $flagManager->method('saveFlag')->willReturnCallback(function (string $code, array $data): bool {
            $this->flag = $data;

            return true;
        });

        $generator = new CategoryGenerator(
            $factory,
            $repository,
            $resource,
            $storeManager,
            $tracker,
            $filesystem,
            new CategorySnapshot($flagManager)
        );

        $profile = new Profile(['code' => 'beauty', 'categories' => $categories, 'category_attributes' => $whitelist]);
        $generator->generate(new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1)), new NullOutput());
    }

    /**
     * A category that keeps its data in a plain array, enough for the generator's setters.
     *
     * @return Category
     */
    private function category(): Category
    {
        return new class extends Category {
            public function __construct()
            {
            }

            public function setAvailableSortBy($availableSortBy)
            {
                return $this->setData('available_sort_by', $availableSortBy);
            }

            public function setStoreId($storeId)
            {
                return $this->setData('store_id', $storeId);
            }

            public function setDefaultSortBy($defaultSortBy)
            {
                return $this->setData('default_sort_by', $defaultSortBy);
            }
        };
    }
}

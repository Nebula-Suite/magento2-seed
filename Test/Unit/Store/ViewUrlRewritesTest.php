<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Store;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\CatalogUrlRewrite\Model\CategoryUrlRewriteGenerator;
use Magento\CatalogUrlRewrite\Model\ProductUrlRewriteGenerator;
use Magento\Catalog\Model\Product;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\UrlRewriteGenerator;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Store\ViewUrlRewrites;

class ViewUrlRewritesTest extends TestCase
{
    public function testCoveredWhenEveryGeneratedRewriteExists(): void
    {
        $existing = [$this->rewrite('bags.html', 'catalog/category/view/id/4'), $this->rewrite('old.html', 'x')];

        self::assertTrue(ViewUrlRewrites::covers($existing, [$this->rewrite('bags.html', 'catalog/category/view/id/4')]));
        self::assertTrue(ViewUrlRewrites::covers([], []));
    }

    public function testNotCoveredWhenARewriteIsMissingOrDiffers(): void
    {
        $existing = [$this->rewrite('bags.html', 'catalog/category/view/id/4')];

        self::assertFalse(ViewUrlRewrites::covers($existing, [$this->rewrite('belts.html', 'catalog/category/view/id/5')]));
        self::assertFalse(ViewUrlRewrites::covers($existing, [$this->rewrite('bags.html', 'catalog/category/view/id/9')]));
        self::assertFalse(ViewUrlRewrites::covers($existing, [$this->rewrite('bags.html', 'catalog/category/view/id/4', 3)]));
        self::assertFalse(ViewUrlRewrites::covers([], [$this->rewrite('bags.html', 'catalog/category/view/id/4')]));
    }

    public function testOtherViewsAreEveryRunViewButThePrimary(): void
    {
        $default = new StoreContext(1, 1, 1, 2, [1], [1 => 'en_US', 3 => 'nl_NL', 4 => 'de_DE'], ['nl' => 3, 'de' => 4]);
        $topology = new StoreContext(2, 5, 7, 8, [2], [7 => 'en_US', 9 => 'fr_FR']);
        $single = new StoreContext(1, 2, 6, 3, [1], [6 => 'en_US']);

        self::assertSame([3, 4], UrlRewriteGenerator::otherViewIds($default));
        self::assertSame([9], UrlRewriteGenerator::otherViewIds($topology));
        self::assertSame([], UrlRewriteGenerator::otherViewIds($single));
    }

    public function testEveryViewGetsTheRewriteCountOfTheWholeCategoryTree(): void
    {
        // Root 2 holds levels 2 and 3 and 4: three levels below the root.
        $tree = [[10, 2], [11, 2], [20, 3], [21, 3], [30, 4]];
        $counts = [];
        foreach ([1, 3, 4] as $storeId) {
            $counts[$storeId] = $this->syncCountFor($storeId, $tree);
        }

        self::assertSame(count($tree), $counts[1]);
        self::assertSame($counts[1], $counts[3]);
        self::assertSame($counts[1], $counts[4]);
    }

    /**
     * Runs sync() against a fake category tree and returns how many category rewrites got written.
     *
     * @param int $storeId
     * @param array<int, array{0: int, 1: int}> $tree [category id, level] pairs below root 2
     * @return int
     */
    private function syncCountFor(int $storeId, array $tree): int
    {
        $categoryFactory = $this->createMock(CategoryFactory::class);
        $loader = $this->createMock(Category::class);
        $loader->method('getCategories')->willReturnCallback(
            function (int $root, int $recursion) use ($tree, $storeId) {
                $categories = [];
                foreach ($tree as [$id, $level]) {
                    if ($recursion !== 0 && $level - 1 > $recursion) {
                        continue;
                    }
                    $category = $this->createMock(Category::class);
                    $category->method('setStoreId')->willReturnSelf();
                    $category->method('getId')->willReturn($id);
                    $categories[] = $category;
                }
                $collection = $this->createMock(Collection::class);
                $collection->method('getIterator')->willReturn(new \ArrayIterator($categories));

                return $collection;
            }
        );
        $categoryFactory->method('create')->willReturn($loader);

        $categoryGenerator = $this->createMock(CategoryUrlRewriteGenerator::class);
        $categoryGenerator->method('generate')->willReturnCallback(
            fn (Category $category) => [$this->rewrite('c' . $category->getId() . '.html', 't', $storeId)]
        );

        $productCollection = $this->createMock(ProductCollection::class);
        $productCollection->method('addCategoryIds')->willReturnSelf();
        $productCollection->method('addAttributeToSelect')->willReturnSelf();
        $productCollection->method('addStoreFilter')->willReturnSelf();
        $productCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $product = $this->createMock(Product::class);
        $product->method('getCollection')->willReturn($productCollection);
        $productFactory = $this->createMock(ProductFactory::class);
        $productFactory->method('create')->willReturn($product);

        $finder = $this->createMock(UrlFinderInterface::class);
        $finder->method('findAllByData')->willReturn([]);
        $persist = $this->createMock(UrlPersistInterface::class);
        $written = 0;
        $persist->method('replace')->willReturnCallback(function (array $urls) use (&$written): void {
            $written = count($urls);
        });

        (new ViewUrlRewrites(
            $categoryFactory,
            $productFactory,
            $categoryGenerator,
            $this->createMock(ProductUrlRewriteGenerator::class),
            $finder,
            $persist
        ))->sync($storeId, 2);

        return $written;
    }

    private function rewrite(string $request, string $target, int $store = 2): UrlRewrite
    {
        return (new UrlRewrite([], new Json()))
            ->setStoreId($store)
            ->setEntityType('category')
            ->setEntityId(4)
            ->setRequestPath($request)
            ->setTargetPath($target)
            ->setRedirectType(0);
    }
}

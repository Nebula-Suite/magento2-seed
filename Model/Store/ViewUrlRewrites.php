<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Store;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ProductFactory;
use Magento\CatalogUrlRewrite\Model\CategoryUrlRewriteGenerator;
use Magento\CatalogUrlRewrite\Model\ProductUrlRewriteGenerator;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;

/**
 * Builds the catalog URL rewrites of one store view the way Magento does when a view is saved in
 * admin (CatalogUrlRewrite's Store\View plugin, registered for adminhtml only, so CLI saves skip it):
 * every category under the view's root and every product in the view. Writes only when the generated
 * set differs from what the view already has, so a rerun leaves the table alone.
 */
class ViewUrlRewrites
{
    public function __construct(
        private readonly CategoryFactory $categoryFactory,
        private readonly ProductFactory $productFactory,
        private readonly CategoryUrlRewriteGenerator $categoryUrlRewriteGenerator,
        private readonly ProductUrlRewriteGenerator $productUrlRewriteGenerator,
        private readonly UrlFinderInterface $urlFinder,
        private readonly UrlPersistInterface $urlPersist
    ) {
    }

    /**
     * Brings the view's category and product rewrites in line with its catalog.
     *
     * @param int $storeId
     * @param int $rootCategoryId
     * @return int rewrites written, 0 when the view was already complete
     */
    public function sync(int $storeId, int $rootCategoryId): int
    {
        $generated = array_merge($this->categoryUrls($rootCategoryId, $storeId), $this->productUrls($storeId));
        $existing = $this->urlFinder->findAllByData([
            UrlRewrite::STORE_ID => $storeId,
            UrlRewrite::ENTITY_TYPE => [
                CategoryUrlRewriteGenerator::ENTITY_TYPE,
                ProductUrlRewriteGenerator::ENTITY_TYPE,
            ],
        ]);
        if (self::covers($existing, $generated)) {
            return 0;
        }

        $this->urlPersist->replace($generated);

        return count($generated);
    }

    /**
     * True when every generated rewrite already exists unchanged, so writing would only renumber rows.
     *
     * @param UrlRewrite[] $existing
     * @param UrlRewrite[] $generated
     * @return bool
     */
    public static function covers(array $existing, array $generated): bool
    {
        $have = [];
        foreach ($existing as $rewrite) {
            $have[self::key($rewrite)] = true;
        }
        foreach ($generated as $rewrite) {
            if (!isset($have[self::key($rewrite)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param UrlRewrite $rewrite
     * @return string
     */
    private static function key(UrlRewrite $rewrite): string
    {
        return json_encode([
            (int) $rewrite->getStoreId(),
            (string) $rewrite->getEntityType(),
            (int) $rewrite->getEntityId(),
            (string) $rewrite->getRequestPath(),
            (string) $rewrite->getTargetPath(),
            (int) $rewrite->getRedirectType(),
            $rewrite->getMetadata() ?: [],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param int $rootCategoryId
     * @param int $storeId
     * @return UrlRewrite[]
     */
    private function categoryUrls(int $rootCategoryId, int $storeId): array
    {
        $urls = [];
        $categories = $this->categoryFactory->create()->getCategories($rootCategoryId, 0, false, true, false);
        $categories->setStoreId($storeId);
        foreach ($categories as $category) {
            /** @var Category $category */
            $category->setStoreId($storeId);
            $urls[] = $this->categoryUrlRewriteGenerator->generate($category);
        }

        return array_values(array_merge([], ...$urls));
    }

    /**
     * @param int $storeId
     * @return UrlRewrite[]
     */
    private function productUrls(int $storeId): array
    {
        $urls = [];
        $collection = $this->productFactory->create()
            ->getCollection()
            ->addCategoryIds()
            ->addAttributeToSelect(['name', 'url_path', 'url_key', 'visibility'])
            ->addStoreFilter($storeId);
        foreach ($collection as $product) {
            /** @var Product $product */
            $product->setStoreId($storeId);
            $urls[] = $this->productUrlRewriteGenerator->generate($product);
        }

        return array_values(array_merge([], ...$urls));
    }
}

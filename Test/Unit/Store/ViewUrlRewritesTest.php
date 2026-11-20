<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Store;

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

<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Plugin;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Escaper;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Switcher\RenderedStore;
use Siteation\Seed\Plugin\StoreSwitcherInjector;

class StoreSwitcherInjectorTest extends TestCase
{
    public function testMarksTheStoreRenderedInThisRequest(): void
    {
        $rendered = new RenderedStore();
        $rendered->set(1);

        $body = $this->inject($rendered);

        self::assertMatchesRegularExpression('/<span[^>]*>Default<\/span>/', $body);
        self::assertMatchesRegularExpression('/<a [^>]*>Track<\/a>/', $body);
    }

    public function testCachedPageMarksItsOwnStoreNotTheCookieStore(): void
    {
        $cached = '<html><body>page<!--siteation-seed-store:1--></body></html>';

        $body = $this->inject(new RenderedStore(), true, $cached, 50);

        self::assertMatchesRegularExpression('/<span[^>]*>Default<\/span>/', $body);
        self::assertMatchesRegularExpression('/<a [^>]*>Track<\/a>/', $body);
    }

    public function testMarksNoStoreWhenThePageStoreIsUnknown(): void
    {
        $body = $this->inject(new RenderedStore());

        self::assertStringContainsString('data-nebula-dev-bar', $body);
        self::assertDoesNotMatchRegularExpression('/<span[^>]*>(Default|Track)<\/span>/', $body);
    }

    public function testMarksTheEmulatedStoreAfterEmulationEnded(): void
    {
        $rendered = new RenderedStore();
        $rendered->set(50);

        $body = $this->inject($rendered, true, null, 1);

        self::assertMatchesRegularExpression('/<span[^>]*>Track<\/span>/', $body);
        self::assertMatchesRegularExpression('/<a [^>]*>Default<\/a>/', $body);
    }

    public function testBarCarriesTheScanExclusionAttribute(): void
    {
        $body = $this->inject(new RenderedStore());

        self::assertMatchesRegularExpression('/<div data-nebula-dev-bar style="position:fixed/', $body);
    }

    public function testEveryPillIsAtLeast24PixelsHigh(): void
    {
        $body = $this->inject(new RenderedStore());

        preg_match_all('/<(?:a|span) [^>]*style="([^"]*)"[^>]*>(?:Default|Track)</', $body, $matches);
        self::assertCount(2, $matches[1]);
        foreach ($matches[1] as $style) {
            self::assertStringContainsString('min-height:24px', $style);
            self::assertStringContainsString('display:inline-flex', $style);
            self::assertStringContainsString('padding:6px 12px', $style);
        }
    }

    public function testBarIsOnByDefaultFlag(): void
    {
        self::assertStringContainsString('data-nebula-dev-bar', $this->inject(new RenderedStore(), true));
    }

    public function testBarIsLeftOutWhenTheFlagIsOff(): void
    {
        $body = $this->inject(new RenderedStore(), false);

        self::assertSame('', $body, 'the response body is never rewritten');
    }

    private function inject(
        RenderedStore $rendered,
        bool $barOn = true,
        ?string $page = null,
        int $requestStoreId = 1
    ): string
    {
        $stores = [1 => $this->store(1, 'Default'), 50 => $this->store(50, 'Track')];
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($stores[$requestStoreId]);
        $storeManager->method('getStores')->willReturn($stores);

        $sent = '';
        $response = $this->createStub(HttpResponse::class);
        $response->method('getBody')->willReturn($page ?? '<html><body>page</body></html>');
        $response->method('setBody')->willReturnCallback(
            function (string $body) use (&$sent, $response): HttpResponse {
                $sent = $body;

                return $response;
            }
        );

        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $escaper->method('escapeUrl')->willReturnArgument(0);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path): bool => $path === StoreSwitcherInjector::CONFIG_STORE_BAR && $barOn
        );

        (new StoreSwitcherInjector($storeManager, $escaper, $rendered, $scopeConfig))->beforeSendResponse($response);

        return $sent;
    }

    private function store(int $id, string $name): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($id);
        $store->method('getName')->willReturn($name);
        $store->method('getIsActive')->willReturn(true);
        $store->method('getBaseUrl')->willReturn('https://example.test/' . $id . '/');

        return $store;
    }
}

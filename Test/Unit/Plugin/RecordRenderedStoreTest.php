<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Plugin;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\Result\Page;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Switcher\RenderedStore;
use Siteation\Seed\Plugin\RecordRenderedStore;

class RecordRenderedStoreTest extends TestCase
{
    public function testRecordsTheStoreThePageWasRenderedFor(): void
    {
        $rendered = new RenderedStore();
        $plugin = new RecordRenderedStore($this->storeManagerFor(50), $rendered);
        $page = $this->createStub(Page::class);

        $result = $plugin->afterRenderResult($page, $page, $this->createStub(ResponseInterface::class));

        self::assertSame(50, $rendered->get());
        self::assertSame($page, $result);
    }

    public function testWritesTheStoreIntoThePageBody(): void
    {
        $sent = '';
        $response = $this->createStub(HttpResponse::class);
        $response->method('getBody')->willReturn('<html><body>page</body></html>');
        $response->method('setBody')->willReturnCallback(
            function (string $body) use (&$sent, $response): HttpResponse {
                $sent = $body;

                return $response;
            }
        );
        $page = $this->createStub(Page::class);

        (new RecordRenderedStore($this->storeManagerFor(50), new RenderedStore()))
            ->afterRenderResult($page, $page, $response);

        self::assertSame('<html><body>page<!--siteation-seed-store:50--></body></html>', $sent);
    }

    private function storeManagerFor(int $storeId): StoreManagerInterface
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($storeId);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return $storeManager;
    }
}

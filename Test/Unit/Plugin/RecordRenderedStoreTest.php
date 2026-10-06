<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Plugin;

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

    private function storeManagerFor(int $storeId): StoreManagerInterface
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($storeId);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return $storeManager;
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Run;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Run\CacheCleaner;
use Symfony\Component\Console\Output\NullOutput;

class CacheCleanerTest extends TestCase
{
    public function testCleansEachTypeAndTheCmsTags(): void
    {
        $cleaned = [];
        $typeList = $this->createMock(TypeListInterface::class);
        $typeList->method('cleanType')->willReturnCallback(function (string $type) use (&$cleaned): void {
            $cleaned[] = $type;
        });
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('clean')->with(['cms_p', 'cms_b']);

        (new CacheCleaner($typeList, $cache, ['config', 'full_page'], ['cms_p', 'cms_b']))->clean(new NullOutput());

        self::assertSame(['config', 'full_page'], $cleaned);
    }

    public function testSkipsTagCleanWhenNoTagsConfigured(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::never())->method('clean');

        (new CacheCleaner($this->createStub(TypeListInterface::class), $cache, ['config']))->clean(new NullOutput());
    }
}

<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Store;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Nebula\Seed\Model\Store\ViewLocale;
use Nebula\Seed\Model\Tracking\ContentHash;
use Nebula\Seed\Model\Tracking\EntityTracker;

class ViewLocaleTest extends TestCase
{
    private const KEY = 'stores/20/general/locale/code';

    /** @var string|null locale row in core_config_data, null when absent */
    private ?string $row = null;

    /** @var string|null hash the tracker holds */
    private ?string $hash = null;

    private int $writes = 0;

    public function testFirstRunWritesAndRecordsTheHash(): void
    {
        $this->assertTrue($this->viewLocale()->apply('r1', 'beauty', 20, 'nl_NL'));
        $this->assertSame('nl_NL', $this->row);
        $this->assertSame(ContentHash::of(['value' => 'nl_NL']), $this->hash);
    }

    public function testSecondRunWritesNothing(): void
    {
        $viewLocale = $this->viewLocale();
        $viewLocale->apply('r1', 'beauty', 20, 'nl_NL');

        $this->assertFalse($viewLocale->apply('r2', 'beauty', 20, 'nl_NL'));
        $this->assertSame(1, $this->writes);
    }

    public function testLocaleChangedByTheMerchantSurvives(): void
    {
        $viewLocale = $this->viewLocale();
        $viewLocale->apply('r1', 'beauty', 20, 'nl_NL');
        $this->row = 'nl_BE';

        $this->assertFalse($viewLocale->apply('r2', 'beauty', 20, 'nl_NL'));
        $this->assertSame('nl_BE', $this->row);
    }

    public function testShippedChangeReplacesAnUntouchedLocale(): void
    {
        $viewLocale = $this->viewLocale();
        $viewLocale->apply('r1', 'beauty', 20, 'nl_NL');

        $this->assertTrue($viewLocale->apply('r2', 'beauty', 20, 'nl_BE'));
        $this->assertSame('nl_BE', $this->row);
        $this->assertSame(ContentHash::of(['value' => 'nl_BE']), $this->hash);
    }

    public function testRowFromBeforeHashesIsAdoptedWithoutAWrite(): void
    {
        $this->row = 'nl_NL';

        $this->assertFalse($this->viewLocale()->apply('r1', 'beauty', 20, 'nl_NL'));
        $this->assertSame(0, $this->writes);
        $this->assertSame(ContentHash::of(['value' => 'nl_NL']), $this->hash);
    }

    public function testUntrackedLocaleOfAnotherValueStays(): void
    {
        $this->row = 'nl_NL';

        $this->assertFalse($this->viewLocale()->apply('r1', 'beauty', 20, 'en_IE'));
        $this->assertSame('nl_NL', $this->row);
        $this->assertNull($this->hash);
    }

    public function testClaimReplacesAnUntrackedLocale(): void
    {
        $this->row = 'nl_NL';

        $this->assertTrue($this->viewLocale()->apply('r1', 'beauty', 20, 'en_IE', true));
        $this->assertSame('en_IE', $this->row);
        $this->assertSame(ContentHash::of(['value' => 'en_IE']), $this->hash);
    }

    private function viewLocale(): ViewLocale
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(Mysql::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturnCallback(fn (): string|false => $this->row ?? false);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('contentHash')->willReturnCallback(fn (): ?string => $this->hash);
        $tracker->method('saveContentHash')->willReturnCallback(
            function (string $profile, string $type, string $key, string $hash): void {
                $this->assertSame(self::KEY, $key);
                $this->hash = $hash;
            }
        );

        $writer = $this->createStub(WriterInterface::class);
        $writer->method('save')->willReturnCallback(function (string $path, string $value): void {
            $this->row = $value;
            $this->writes++;
        });

        return new ViewLocale($resource, $tracker, $writer);
    }
}

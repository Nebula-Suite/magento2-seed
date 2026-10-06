<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Store;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Store\BaseUrlCarrier;
use Siteation\Seed\Model\Tracking\EntityTracker;

class BaseUrlCarrierTest extends TestCase
{
    private const URL = 'https://track.nebula-dev-1.test/';

    public function testCaptureGroupsTheTrackedViewsBaseUrlsByViewCode(): void
    {
        $rows = [
            ['code' => 'track', 'path' => 'web/unsecure/base_url', 'value' => self::URL],
            ['code' => 'track', 'path' => 'web/secure/base_url', 'value' => self::URL],
        ];

        $snapshot = $this->carrier(['track'], $rows)->capture('track');

        $this->assertSame(
            ['track' => ['web/unsecure/base_url' => self::URL, 'web/secure/base_url' => self::URL]],
            $snapshot
        );
    }

    public function testCaptureSkipsTheQueryWhenTheProfileTracksNoStoreView(): void
    {
        $this->assertSame([], $this->carrier([], [['code' => 'x', 'path' => 'p', 'value' => 'v']])->capture('track'));
    }

    public function testRestoreWritesTheBaseUrlsOntoTheRecreatedViewWithTheNewStoreId(): void
    {
        $saved = [];
        $carrier = $this->carrier([], [], 44, null, $saved);

        $written = $carrier->restore(['track' => ['web/unsecure/base_url' => self::URL, 'web/secure/base_url' => self::URL]]);

        $this->assertSame(2, $written);
        $this->assertSame(['web/unsecure/base_url', 'stores', 44, self::URL], $saved[0]);
        $this->assertSame(['web/secure/base_url', 'stores', 44, self::URL], $saved[1]);
    }

    public function testRestoreKeepsABaseUrlTheNewRunWroteItself(): void
    {
        $saved = [];
        $carrier = $this->carrier([], [], 44, '12', $saved);

        $this->assertSame(0, $carrier->restore(['track' => ['web/unsecure/base_url' => self::URL]]));
        $this->assertSame([], $saved);
    }

    public function testRestoreIgnoresAViewThatWasNotRecreated(): void
    {
        $saved = [];
        $carrier = $this->carrier([], [], 0, null, $saved);

        $this->assertSame(0, $carrier->restore(['track' => ['web/unsecure/base_url' => self::URL]]));
        $this->assertSame([], $saved);
    }

    /**
     * @param string[] $trackedViewCodes
     * @param array<int, array<string, string>> $capturedRows
     * @param int $newStoreId store id the view code resolves to after the clean
     * @param string|null $existingConfigId config row already present on the new view
     * @param array<int, array{0: string, 1: string, 2: int, 3: string}> $saved collects config writes
     */
    private function carrier(
        array $trackedViewCodes,
        array $capturedRows,
        int $newStoreId = 0,
        ?string $existingConfigId = null,
        array &$saved = []
    ): BaseUrlCarrier {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createStub(Mysql::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quote')->willReturnArgument(0);
        $connection->method('fetchAll')->willReturn($capturedRows);
        $calls = 0;
        $connection->method('fetchOne')->willReturnCallback(
            function () use (&$calls, $newStoreId, $existingConfigId) {
                // Alternates: store id lookup, then existing config row lookup per path.
                return $calls++ % 3 === 0 ? (string) $newStoreId : ($existingConfigId ?? false);
            }
        );

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $writer = $this->createStub(WriterInterface::class);
        $writer->method('save')->willReturnCallback(
            function (string $path, string $value, string $scope, int $scopeId) use (&$saved): void {
                $saved[] = [$path, $scope, $scopeId, $value];
            }
        );

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn(array_map(
            static fn (string $code): array => [
                'entity_type' => EntityTracker::TYPE_STORE_VIEW,
                'entity_id' => '9',
                'natural_key' => $code,
            ],
            $trackedViewCodes
        ));

        return new BaseUrlCarrier($resource, $writer, $tracker);
    }
}

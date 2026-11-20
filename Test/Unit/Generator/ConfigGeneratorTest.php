<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Activation\AppliedSnapshot;
use Siteation\Seed\Model\Generator\ConfigGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class ConfigGeneratorTest extends TestCase
{
    private const CONFIG = [
        'values' => ['general/country/allow' => ['NL', 'BE'], 'catalog/frontend/flat' => true],
        'currency' => ['default' => 'EUR', 'allow' => ['EUR', 'USD']],
    ];

    public function testTracksStoreScopeValuesAndRemembersThemInTheSnapshot(): void
    {
        $tracked = [];
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key) use (&$tracked): void {
                $tracked[] = [$type, $key];
            }
        );
        $merged = [];
        $snapshot = $this->createStub(AppliedSnapshot::class);
        $snapshot->method('merge')->willReturnCallback(
            function (string $profile, array $values) use (&$merged): void {
                $merged = [$profile, $values];
            }
        );

        $context = $this->context(self::CONFIG);
        $context->setStore(new StoreContext(1, 4, 7, 50));
        (new ConfigGenerator($this->createStub(WriterInterface::class), $this->createStub(ResourceConnection::class), $tracker, $snapshot))
            ->generate($context, new NullOutput());

        self::assertSame([
            [EntityTracker::TYPE_CONFIG, 'stores/7/general/country/allow'],
            [EntityTracker::TYPE_CONFIG, 'stores/7/catalog/frontend/flat'],
            [EntityTracker::TYPE_CONFIG, 'stores/7/currency/options/default'],
            [EntityTracker::TYPE_CONFIG, 'stores/7/currency/options/allow'],
        ], $tracked);
        self::assertSame(['beauty', [
            'general/country/allow' => 'NL,BE',
            'catalog/frontend/flat' => '1',
            'currency/options/default' => 'EUR',
            'currency/options/allow' => 'EUR,USD',
        ]], $merged);
    }

    public function testWritesEachExtraViewWithItsOwnOverridesAndLeavesThePrimaryAlone(): void
    {
        $saved = [];
        $writer = $this->createStub(WriterInterface::class);
        $writer->method('save')->willReturnCallback(
            function (string $path, string $value, string $scope, int $scopeId) use (&$saved): void {
                $saved[$scopeId][$path] = $value;
            }
        );
        $tracked = [];
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key) use (&$tracked): void {
                $tracked[] = $key;
            }
        );
        $merged = [];
        $snapshot = $this->createStub(AppliedSnapshot::class);
        $snapshot->method('merge')->willReturnCallback(
            function (string $key, array $values) use (&$merged): void {
                $merged[$key] = $values;
            }
        );

        $context = $this->context(self::CONFIG + ['views' => ['nl' => ['general/store_information/name' => 'Winkel']]]);
        $context->setStore(new StoreContext(1, 1, 1, 2, [1], [1 => 'en_IE', 20 => 'nl_NL'], ['nl' => 20]));
        (new ConfigGenerator($writer, $this->createStub(ResourceConnection::class), $tracker, $snapshot))
            ->generate($context, new NullOutput());

        self::assertArrayNotHasKey('general/store_information/name', $saved[1]);
        self::assertSame('Winkel', $saved[20]['general/store_information/name']);
        self::assertSame('NL,BE', $saved[20]['general/country/allow']);
        self::assertContains('stores/20/general/store_information/name', $tracked);
        self::assertSame('Winkel', $merged['beauty@nl']['general/store_information/name']);
        self::assertArrayNotHasKey('general/store_information/name', $merged['beauty']);
    }

    public function testTracksNothingWhenWrittenAtDefaultScope(): void
    {
        $tracker = $this->createMock(EntityTracker::class);
        $tracker->expects(self::never())->method('record');
        $snapshot = $this->createMock(AppliedSnapshot::class);
        $snapshot->expects(self::never())->method('merge');

        (new ConfigGenerator($this->createStub(WriterInterface::class), $this->createStub(ResourceConnection::class), $tracker, $snapshot))
            ->generate($this->context(self::CONFIG), new NullOutput());
    }

    /** @param array<string, mixed> $config */
    private function context(array $config): RunContext
    {
        $profile = new Profile(['code' => 'beauty', 'config' => $config], '/srv/seed/beauty');

        return new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
    }
}

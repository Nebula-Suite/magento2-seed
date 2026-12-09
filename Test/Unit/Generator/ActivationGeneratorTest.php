<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Generator;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Theme\Model\Theme;
use PHPUnit\Framework\TestCase;
use Nebula\Seed\Model\Activation\ActivationValues;
use Nebula\Seed\Model\Activation\AppliedSnapshot;
use Nebula\Seed\Model\Generator\ActivationGenerator;
use Nebula\Seed\Model\Profile\Profile;
use Nebula\Seed\Model\Random\SeededRandom;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Run\StoreContext;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class ActivationGeneratorTest extends TestCase
{
    public function testWritesThemeSkinAndConfigAtProfileStoreViewAndTracksThem(): void
    {
        $saved = [];
        $writer = $this->createStub(WriterInterface::class);
        $writer->method('save')->willReturnCallback(
            function (string $path, string $value, string $scope, int $scopeId) use (&$saved): void {
                $saved[] = [$path, $value, $scope, $scopeId];
            }
        );
        $tracked = [];
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key) use (&$tracked): void {
                $tracked[] = [$type, $key];
            }
        );

        $context = $this->context([
            'theme' => 'Nebula/Storefront',
            'skin' => 'beauty',
            'config' => ['nebula_storefront/components/header_variant' => 'centered', 'catalog/show_card_swatches' => true],
        ]);
        $context->setStore(new StoreContext(1, 4, 7, 50));

        (new ActivationGenerator($writer, new ActivationValues($this->themes(12)), $tracker, $this->stores(), $this->snapshot()))->generate($context, new NullOutput());

        self::assertSame([
            ['design/theme/theme_id', '12', 'stores', 7],
            [ActivationGenerator::SKIN_PATH, 'beauty', 'stores', 7],
            ['nebula_storefront/components/header_variant', 'centered', 'stores', 7],
            ['catalog/show_card_swatches', '1', 'stores', 7],
        ], $saved);
        self::assertSame([EntityTracker::TYPE_CONFIG, 'stores/7/nebula_storefront/skin/active'], $tracked[1]);
        self::assertCount(4, $tracked);
    }

    public function testWritesInheritedAndOwnValuesAtEachExtraView(): void
    {
        $saved = [];
        $writer = $this->createStub(WriterInterface::class);
        $writer->method('save')->willReturnCallback(
            function (string $path, string $value, string $scope, int $scopeId) use (&$saved): void {
                $saved[$scopeId][$path] = $value;
            }
        );
        $merged = [];
        $snapshot = $this->createStub(AppliedSnapshot::class);
        $snapshot->method('merge')->willReturnCallback(
            function (string $key, array $values) use (&$merged): void {
                $merged[$key] = $values;
            }
        );

        $context = $this->context([
            'theme' => 'Nebula/Storefront',
            'skin' => 'sample',
            'config' => ['nebula_storefront/components/header_variant' => 'centered'],
            'views' => ['harbour' => ['skin' => 'harbour', 'config' => ['nebula_storefront/components/header_variant' => 'split']]],
        ]);
        $context->setStore(new StoreContext(1, 1, 1, 2, [1], [1 => 'en_IE', 20 => 'nl_NL', 21 => 'en_IE'], ['nl' => 20, 'harbour' => 21]));

        (new ActivationGenerator($writer, new ActivationValues($this->themes(12)), $this->createStub(EntityTracker::class), $this->stores(), $snapshot))
            ->generate($context, new NullOutput());

        $primary = [
            'design/theme/theme_id' => '12',
            ActivationGenerator::SKIN_PATH => 'sample',
            'nebula_storefront/components/header_variant' => 'centered',
        ];
        self::assertSame($primary, $saved[1]);
        self::assertSame($primary, $saved[20]);
        self::assertSame('harbour', $saved[21][ActivationGenerator::SKIN_PATH]);
        self::assertSame('split', $saved[21]['nebula_storefront/components/header_variant']);
        self::assertSame('12', $saved[21]['design/theme/theme_id']);
        self::assertSame(['beauty', 'beauty@nl', 'beauty@harbour'], array_keys($merged));
        self::assertSame('harbour', $merged['beauty@harbour'][ActivationGenerator::SKIN_PATH]);
    }

    public function testRefusesWithoutOwnStoreView(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects(self::never())->method('save');

        $this->expectExceptionMessage('own store view');
        (new ActivationGenerator($writer, new ActivationValues($this->themes(12)), $this->createStub(EntityTracker::class), $this->stores(), $this->snapshot()))
            ->generate($this->context(['skin' => 'beauty']), new NullOutput());
    }

    public function testRefusesUnknownTheme(): void
    {
        $context = $this->context(['theme' => 'Nebula/Absent']);
        $context->setStore(new StoreContext(1, 4, 7, 50));

        $this->expectExceptionMessage('not registered');
        (new ActivationGenerator(
            $this->createStub(WriterInterface::class),
            new ActivationValues($this->themes(null)),
            $this->createStub(EntityTracker::class),
            $this->stores(),
            $this->snapshot()
        ))->generate($context, new NullOutput());
    }

    public function testWritesNothingWhenTheStoreViewIsGone(): void
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willThrowException(new NoSuchEntityException());
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects(self::never())->method('save');
        $context = $this->context(['skin' => 'beauty']);
        $context->setStore(new StoreContext(1, 4, 7, 50));

        $this->expectExceptionMessage('no longer exists');
        (new ActivationGenerator($writer, new ActivationValues($this->themes(12)), $this->createStub(EntityTracker::class), $stores, $this->snapshot()))
            ->generate($context, new NullOutput());
    }

    private function snapshot(): AppliedSnapshot
    {
        return $this->createStub(AppliedSnapshot::class);
    }

    private function stores(): StoreManagerInterface
    {
        return $this->createStub(StoreManagerInterface::class);
    }

    private function themes(?int $id): ThemeProviderInterface
    {
        $theme = $this->createStub(Theme::class);
        $theme->method('getId')->willReturn($id);
        $provider = $this->createStub(ThemeProviderInterface::class);
        $provider->method('getThemeByFullPath')->willReturn($theme);

        return $provider;
    }

    /** @param array<string, mixed> $activation */
    private function context(array $activation): RunContext
    {
        $profile = new Profile(['code' => 'beauty', 'activation' => $activation], '/srv/seed/beauty');

        return new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Theme\Model\Theme;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Activation\ActivationValues;
use Siteation\Seed\Model\Activation\AppliedSnapshot;
use Siteation\Seed\Model\Generator\ActivationGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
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
            'theme' => 'Nebula/Nft',
            'skin' => 'beauty',
            'config' => ['nebula_nft/components/header_variant' => 'centered', 'catalog/show_card_swatches' => true],
        ]);
        $context->setStore(new StoreContext(1, 4, 7, 50));

        (new ActivationGenerator($writer, new ActivationValues($this->themes(12)), $tracker, $this->stores(), $this->snapshot()))->generate($context, new NullOutput());

        self::assertSame([
            ['design/theme/theme_id', '12', 'stores', 7],
            [ActivationGenerator::SKIN_PATH, 'beauty', 'stores', 7],
            ['nebula_nft/components/header_variant', 'centered', 'stores', 7],
            ['catalog/show_card_swatches', '1', 'stores', 7],
        ], $saved);
        self::assertSame([EntityTracker::TYPE_CONFIG, 'stores/7/nebula_nft/skin/active'], $tracked[1]);
        self::assertCount(4, $tracked);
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

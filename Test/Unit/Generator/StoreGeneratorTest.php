<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Group;
use Magento\Store\Model\GroupFactory;
use Magento\Store\Model\ResourceModel\Group as GroupResource;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Model\ResourceModel\Website as WebsiteResource;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use Magento\Store\Model\WebsiteFactory;
use PHPUnit\Framework\TestCase;
use Nebula\Seed\Model\Generator\StoreGenerator;
use Nebula\Seed\Model\Profile\Profile;
use Nebula\Seed\Model\Random\SeededRandom;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Store\ValetEnvWriter;
use Nebula\Seed\Model\Store\ViewLocale;
use Nebula\Seed\Model\Store\ViewOwnership;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class StoreGeneratorTest extends TestCase
{
    public function testSingleStoreLeavesTheWebsiteDefaultGroupAlone(): void
    {
        $website = $this->createMock(Website::class);
        $website->method('getId')->willReturn(1);
        $website->method('getDefaultGroupId')->willReturn(1);
        $website->expects(self::never())->method('setDefaultGroupId');
        $websiteFactory = $this->createStub(WebsiteFactory::class);
        $websiteFactory->method('create')->willReturn($website);
        $websiteResource = $this->createMock(WebsiteResource::class);
        $websiteResource->expects(self::never())->method('save');

        $generator = $this->generator($websiteFactory, $websiteResource);
        $generator->generate($this->context(), new NullOutput());
    }

    public function testTopologyLeavesAnExistingWebsiteDefaultGroupAlone(): void
    {
        $website = $this->createMock(Website::class);
        $website->method('getId')->willReturn(1);
        $website->method('getDefaultGroupId')->willReturn(1);
        $website->expects(self::never())->method('setDefaultGroupId');
        $websiteFactory = $this->createStub(WebsiteFactory::class);
        $websiteFactory->method('create')->willReturn($website);
        $websiteResource = $this->createMock(WebsiteResource::class);
        $websiteResource->expects(self::never())->method('save');

        $group = $this->createStub(Group::class);
        $group->method('getId')->willReturn(9);
        $group->method('getDefaultStoreId')->willReturn(7);
        $groupFactory = $this->createStub(GroupFactory::class);
        $groupFactory->method('create')->willReturn($group);

        $generator = $this->generator(
            $websiteFactory,
            $websiteResource,
            $groupFactory,
            [EntityTracker::TYPE_WEBSITE]
        );
        $generator->generate($this->topologyContext(), new NullOutput());
    }

    public function testDefaultShapeCreatesNothingAndTargetsTheDefaultView(): void
    {
        $websiteResource = $this->createMock(WebsiteResource::class);
        $websiteResource->expects(self::never())->method('save');
        $context = $this->defaultContext();

        $generator = $this->generator($this->createStub(WebsiteFactory::class), $websiteResource);
        $generator->generate($context, new NullOutput());

        $store = $context->getStore();
        self::assertSame(1, $store->websiteId);
        self::assertSame(9, $store->storeGroupId);
        self::assertSame(7, $store->storeViewId);
        self::assertSame(50, $store->rootCategoryId);
        self::assertSame([7 => 'en_IE'], $store->viewLocales);
    }

    public function testDefaultShapeRebuildsTheHostMapSoStaleRunCodesGo(): void
    {
        $hostMap = $this->createMock(ValetEnvWriter::class);
        $hostMap->expects(self::once())->method('rebuild');

        $generator = $this->generator(
            $this->createStub(WebsiteFactory::class),
            $this->createStub(WebsiteResource::class),
            null,
            [],
            $hostMap
        );
        $generator->generate($this->defaultContext(), new NullOutput());
    }

    public function testDefaultShapeWritesLocaleToTheProfilesOwnViewNotTheDefaultView(): void
    {
        $profileView = $this->createStub(StoreInterface::class);
        $profileView->method('getId')->willReturn(39);
        $profileView->method('getWebsiteId')->willReturn(1);
        $profileView->method('getStoreGroupId')->willReturn(39);
        $viewLocale = $this->createMock(ViewLocale::class);
        $viewLocale->expects(self::once())->method('apply')->with('run', 'beauty', 39, 'en_IE', false);
        $context = $this->defaultContext();

        $generator = $this->generator(
            $this->createStub(WebsiteFactory::class),
            $this->createStub(WebsiteResource::class),
            null,
            [],
            null,
            static fn (string $code): StoreInterface => $profileView,
            viewLocale: $viewLocale
        );
        $generator->generate($context, new NullOutput());

        self::assertSame(39, $context->getStore()->storeViewId);
        self::assertSame([39 => 'en_IE'], $context->getStore()->viewLocales);
    }

    public function testDefaultShapeClaimsTheLocaleOnTheFirstRunOfAProfile(): void
    {
        $viewLocale = $this->createMock(ViewLocale::class);
        $viewLocale->expects(self::once())->method('apply')->with('run', 'beauty', 7, 'en_IE', true);

        $this->generator(
            $this->createStub(WebsiteFactory::class),
            $this->createStub(WebsiteResource::class),
            untrackedTypes: [EntityTracker::TYPE_CONFIG],
            viewLocale: $viewLocale
        )->generate($this->defaultContext(), new NullOutput());
    }

    public function testDefaultShapeFallsBackToTheDefaultViewWhenTheProfileHasNoView(): void
    {
        $viewLocale = $this->createMock(ViewLocale::class);
        $viewLocale->expects(self::once())->method('apply')->with('run', 'beauty', 7, 'en_IE', false);
        $context = $this->defaultContext();

        $generator = $this->generator(
            $this->createStub(WebsiteFactory::class),
            $this->createStub(WebsiteResource::class),
            null,
            [],
            null,
            static fn (string $code): StoreInterface => throw new NoSuchEntityException(),
            viewLocale: $viewLocale
        );
        $generator->generate($context, new NullOutput());

        self::assertSame(7, $context->getStore()->storeViewId);
    }

    public function testDefaultShapeAddsExtraViewsToTheDefaultGroup(): void
    {
        $nl = $this->newView(20);
        $de = $this->newView(21);
        $storeFactory = $this->createStub(StoreFactory::class);
        $storeFactory->method('create')->willReturnOnConsecutiveCalls($nl, $de);
        $storeResource = $this->createMock(StoreResource::class);
        $storeResource->expects(self::exactly(2))->method('save');
        $writes = [];
        $writer = $this->createStub(WriterInterface::class);
        $writer->method('save')->willReturnCallback(
            static function (string $path, string $value, string $scope, int $id) use (&$writes): void {
                $writes[] = [$path, $value, $scope, $id];
            }
        );
        $applied = [];
        $viewLocale = $this->createStub(ViewLocale::class);
        $viewLocale->method('apply')->willReturnCallback(
            static function (string $runId, string $profile, int $viewId, string $locale) use (&$applied): bool {
                $applied[] = [$locale, $viewId];
                return true;
            }
        );
        $context = $this->extraViewsContext();

        $this->generator(
            $this->createStub(WebsiteFactory::class),
            $this->createStub(WebsiteResource::class),
            untrackedTypes: [EntityTracker::TYPE_STORE_VIEW],
            writer: $writer,
            storeFactory: $storeFactory,
            storeResource: $storeResource,
            viewLocale: $viewLocale
        )->generate($context, new NullOutput());

        $store = $context->getStore();
        self::assertSame(7, $store?->storeViewId);
        self::assertSame(['nl' => 20, 'de' => 21], $store->extraViews);
        self::assertSame([7 => 'en_IE', 20 => 'nl_NL', 21 => 'de_DE'], $store->viewLocales);
        foreach ([[$nl, 'nl', 10], [$de, 'de', 20]] as [$view, $code, $sort]) {
            self::assertSame($code, $view->getData('code'));
            self::assertSame(9, $view->getData('group_id'));
            self::assertSame(1, $view->getData('website_id'));
            self::assertSame($sort, $view->getData('sort_order'));
        }
        self::assertSame([['en_IE', 7], ['nl_NL', 20], ['de_DE', 21]], $applied);
        self::assertNotContains(['general/locale/code', 'nl_NL', 'stores', 7], $writes);
    }

    public function testDefaultShapeReusesItsOwnExtraViewsOnASecondRun(): void
    {
        $storeResource = $this->createMock(StoreResource::class);
        $storeResource->expects(self::never())->method('save');
        $context = $this->extraViewsContext();

        $this->generator(
            $this->createStub(WebsiteFactory::class),
            $this->createStub(WebsiteResource::class),
            storeResource: $storeResource
        )->generate($context, new NullOutput());

        self::assertSame(['nl' => 7, 'de' => 7], $context->getStore()?->extraViews);
    }

    public function testDefaultShapeRefusesAViewCodeItDidNotCreate(): void
    {
        $storeResource = $this->createMock(StoreResource::class);
        $storeResource->expects(self::never())->method('save');
        $ownership = $this->createStub(ViewOwnership::class);
        $ownership->method('foreignCodes')->willReturn(['nl']);
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects(self::never())->method('save');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"nl" already exist on this shop and were not created by profile "beauty"');
        $this->generator(
            $this->createStub(WebsiteFactory::class),
            $this->createStub(WebsiteResource::class),
            untrackedTypes: [EntityTracker::TYPE_STORE_VIEW],
            writer: $writer,
            storeResource: $storeResource,
            ownership: $ownership
        )->generate($this->extraViewsContext(), new NullOutput());
    }

    private function newView(int $id): Store
    {
        $view = $this->getMockBuilder(Store::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $view->expects(self::atLeastOnce())->method('getId')->willReturn($id);

        return $view;
    }

    private function extraViewsContext(): RunContext
    {
        $profile = new Profile(['code' => 'beauty', 'store' => [
            'default' => true,
            'locale' => 'en_IE',
            'views' => [
                ['code' => 'nl', 'name' => 'Nederlands', 'locale' => 'nl_NL'],
                ['code' => 'de', 'name' => 'Deutsch', 'locale' => 'de_DE'],
            ],
        ]]);

        return new RunContext('run', 1, $profile, '2026-10-01', new SeededRandom(1));
    }

    private function defaultContext(): RunContext
    {
        $profile = new Profile(['code' => 'beauty', 'store' => ['default' => true, 'locale' => 'en_IE']]);

        return new RunContext('run', 1, $profile, '2026-10-01', new SeededRandom(1));
    }

    private function topologyContext(): RunContext
    {
        $profile = new Profile([
            'code' => 'beauty',
            'store' => [
                'root_category_name' => 'Beauty',
                'websites' => [[
                    'code' => 'base',
                    'name' => 'Main Website',
                    'groups' => [[
                        'code' => 'beauty_group',
                        'name' => 'Beauty',
                        'views' => [['code' => 'beauty', 'name' => 'Beauty']],
                    ]],
                ]],
            ],
        ]);

        return new RunContext('run', 1, $profile, '2026-10-01', new SeededRandom(1));
    }

    private function context(): RunContext
    {
        $profile = new Profile([
            'code' => 'beauty',
            'store' => ['view_code' => 'beauty', 'view_name' => 'Nebula Beauty', 'locale' => 'en_IE'],
        ]);

        return new RunContext('run', 1, $profile, '2026-10-01', new SeededRandom(1));
    }

    private function generator(
        WebsiteFactory $websiteFactory,
        WebsiteResource $websiteResource,
        ?GroupFactory $groupFactory = null,
        array $untrackedTypes = [],
        ?ValetEnvWriter $hostMap = null,
        ?\Closure $getStore = null,
        ?WriterInterface $writer = null,
        ?StoreFactory $storeFactory = null,
        ?StoreResource $storeResource = null,
        ?ViewOwnership $ownership = null,
        ?ViewLocale $viewLocale = null
    ): StoreGenerator {
        $defaultView = $this->createStub(StoreInterface::class);
        $defaultView->method('getWebsiteId')->willReturn(1);
        $defaultView->method('getId')->willReturn(7);
        $defaultView->method('getStoreGroupId')->willReturn(9);
        $view = $this->createStub(StoreInterface::class);
        $view->method('getId')->willReturn(7);
        $view->method('getStoreGroupId')->willReturn(9);
        $group = $this->createStub(GroupInterface::class);
        $group->method('getRootCategoryId')->willReturn(50);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getDefaultStoreView')->willReturn($defaultView);
        $storeManager->method('getStore')->willReturnCallback(
            $getStore ?? static fn (string|int $key): StoreInterface => is_string($key)
                ? throw new NoSuchEntityException()
                : $view
        );
        $storeManager->method('getGroup')->willReturn($group);

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('findEntityId')->willReturnCallback(
            static fn (string $profile, string $type): ?string => in_array($type, $untrackedTypes, true) ? null : '7'
        );

        return new StoreGenerator(
            $this->createStub(CategoryInterfaceFactory::class),
            $this->createStub(CategoryRepositoryInterface::class),
            $websiteFactory,
            $websiteResource,
            $groupFactory ?? $this->createStub(GroupFactory::class),
            $this->createStub(GroupResource::class),
            $storeFactory ?? $this->createStub(StoreFactory::class),
            $storeResource ?? $this->createStub(StoreResource::class),
            $storeManager,
            $writer ?? $this->createStub(WriterInterface::class),
            $this->createStub(ThemeProviderInterface::class),
            $hostMap ?? $this->createStub(ValetEnvWriter::class),
            $tracker,
            $ownership ?? $this->createStub(ViewOwnership::class),
            $viewLocale ?? $this->createStub(ViewLocale::class)
        );
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\GroupFactory;
use Magento\Store\Model\ResourceModel\Group as GroupResource;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Model\ResourceModel\Website as WebsiteResource;
use Magento\Store\Model\StoreFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use Magento\Store\Model\WebsiteFactory;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\StoreGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Store\ValetEnvWriter;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class StoreGeneratorTest extends TestCase
{
    public function testSingleStoreGroupBecomesTheWebsiteDefaultGroup(): void
    {
        $website = $this->createMock(Website::class);
        $website->method('getId')->willReturn(1);
        $website->method('getDefaultGroupId')->willReturn(1);
        $website->expects(self::once())->method('setDefaultGroupId')->with(9)->willReturnSelf();
        $websiteFactory = $this->createStub(WebsiteFactory::class);
        $websiteFactory->method('create')->willReturn($website);
        $websiteResource = $this->createMock(WebsiteResource::class);
        $websiteResource->expects(self::once())->method('save')->with($website);

        $generator = $this->generator($websiteFactory, $websiteResource);
        $generator->generate($this->context(), new NullOutput());
    }

    private function context(): RunContext
    {
        $profile = new Profile([
            'code' => 'beauty',
            'store' => ['view_code' => 'beauty', 'view_name' => 'Nebula Beauty', 'locale' => 'en_IE'],
        ]);

        return new RunContext('run', 1, $profile, '2026-10-01', new SeededRandom(1));
    }

    private function generator(WebsiteFactory $websiteFactory, WebsiteResource $websiteResource): StoreGenerator
    {
        $defaultView = $this->createStub(StoreInterface::class);
        $defaultView->method('getWebsiteId')->willReturn(1);
        $view = $this->createStub(StoreInterface::class);
        $view->method('getId')->willReturn(7);
        $view->method('getStoreGroupId')->willReturn(9);
        $group = $this->createStub(GroupInterface::class);
        $group->method('getRootCategoryId')->willReturn(50);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getDefaultStoreView')->willReturn($defaultView);
        $storeManager->method('getStore')->willReturn($view);
        $storeManager->method('getGroup')->willReturn($group);

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('findEntityId')->willReturn('7');

        return new StoreGenerator(
            $this->createStub(CategoryInterfaceFactory::class),
            $this->createStub(CategoryRepositoryInterface::class),
            $websiteFactory,
            $websiteResource,
            $this->createStub(GroupFactory::class),
            $this->createStub(GroupResource::class),
            $this->createStub(StoreFactory::class),
            $this->createStub(StoreResource::class),
            $storeManager,
            $this->createStub(WriterInterface::class),
            $this->createStub(ThemeProviderInterface::class),
            $this->createStub(ValetEnvWriter::class),
            $tracker
        );
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterfaceFactory;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\Block;
use Magento\Cms\Model\Page;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\CmsGenerator;
use Siteation\Seed\Model\Media\ContentAssetLookupGuard;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

class CmsGeneratorTest extends TestCase
{
    public function testRerunKeepsTrackedPageUntouched(): void
    {
        $existing = $this->page();
        $existing->expects(self::never())->method('setContent');

        $pageFactory = $this->createMock(PageInterfaceFactory::class);
        $pageFactory->expects(self::never())->method('create');
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('getById')->with('222')->willReturn($existing);
        $pageRepository->expects(self::never())->method('save');

        $tracker = $this->tracker([EntityTracker::TYPE_CMS_PAGE . '|beauty-guide' => '222']);
        $tracker->expects(self::never())->method('record');

        $this->generator($pageFactory, $pageRepository, null, null, $tracker)->generate($this->context([
            'pages' => [['identifier' => 'beauty-guide', 'title' => 'Guide', 'content' => '<div class="beauty-skin-card"></div>']],
        ]), new NullOutput());
    }

    public function testPageAndBlockSavesRunInsideTheAssetLookupGuard(): void
    {
        $guard = new ContentAssetLookupGuard();
        $activeDuringSave = [];

        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('save')->willReturnCallback(function (Page $page) use ($guard, &$activeDuringSave): Page {
            $activeDuringSave['page'] = $guard->isActive();
            return $page;
        });
        $pageFactory = $this->createMock(PageInterfaceFactory::class);
        $pageFactory->method('create')->willReturn($this->page());

        $block = $this->createMock(Block::class);
        foreach (['setIdentifier', 'setTitle', 'setContent', 'setIsActive'] as $setter) {
            $block->method($setter)->willReturnSelf();
        }
        $block->method('setData')->willReturnSelf();
        $blockRepository = $this->createMock(BlockRepositoryInterface::class);
        $blockRepository->method('save')->willReturnCallback(function (Block $saved) use ($guard, &$activeDuringSave): Block {
            $activeDuringSave['block'] = $guard->isActive();
            return $saved;
        });
        $blockFactory = $this->createMock(BlockInterfaceFactory::class);
        $blockFactory->method('create')->willReturn($block);

        $this->generator($pageFactory, $pageRepository, $blockFactory, $blockRepository, $this->tracker([]), $guard)->generate($this->context([
            'pages' => [['identifier' => 'guide', 'title' => 'Guide', 'content' => '<img src="import/seed/beauty/a.webp">']],
            'blocks' => [['identifier' => 'promo', 'title' => 'Promo', 'content' => '<img src="import/seed/beauty/b.webp">']],
        ]), new NullOutput());

        self::assertSame(['page' => true, 'block' => true], $activeDuringSave);
        self::assertFalse($guard->isActive());
    }

    public function testRerunKeepsTrackedBlockUntouched(): void
    {
        $existing = $this->block([]);
        $existing->expects(self::never())->method('setContent');

        $blockFactory = $this->createMock(BlockInterfaceFactory::class);
        $blockFactory->expects(self::never())->method('create');
        $blockRepository = $this->createMock(BlockRepositoryInterface::class);
        $blockRepository->method('getById')->with('47')->willReturn($existing);
        $blockRepository->expects(self::never())->method('save');

        $tracker = $this->tracker([EntityTracker::TYPE_CMS_BLOCK . '|promo' => '47']);

        $this->generator(null, null, $blockFactory, $blockRepository, $tracker)->generate($this->context([
            'blocks' => [['identifier' => 'promo', 'title' => 'Promo', 'content' => 'new']],
        ]), new NullOutput());
    }

    public function testRecreatesAndTracksPageWhenTheTrackedOneIsGone(): void
    {
        $fresh = $this->page();
        $fresh->method('getId')->willReturn('300');

        $pageFactory = $this->createMock(PageInterfaceFactory::class);
        $pageFactory->expects(self::once())->method('create')->willReturn($fresh);
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('getById')->willThrowException(new NoSuchEntityException());
        $pageRepository->expects(self::once())->method('save')->willReturn($fresh);

        $tracker = $this->tracker([EntityTracker::TYPE_CMS_PAGE . '|beauty-guide' => '222']);
        $tracker->expects(self::once())->method('record')
            ->with('run-1', 'beauty', EntityTracker::TYPE_CMS_PAGE, '300', 'beauty-guide');

        $this->generator($pageFactory, $pageRepository, null, null, $tracker)->generate($this->context([
            'pages' => [['identifier' => 'beauty-guide', 'title' => 'Guide', 'content' => 'x']],
        ]), new NullOutput());
    }

    public function testPageMetaFieldsAreWrittenWhenTheEntryCarriesThem(): void
    {
        $page = $this->page();
        $page->expects(self::once())->method('setMetaTitle')->with('Guide | Beauty');
        $page->expects(self::once())->method('setMetaDescription')->with('All about skincare.');
        $page->expects(self::once())->method('setMetaKeywords')->with('skin, care');

        $pageFactory = $this->createMock(PageInterfaceFactory::class);
        $pageFactory->method('create')->willReturn($page);
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('save')->willReturn($page);

        $this->generator($pageFactory, $pageRepository, null, null, $this->tracker([]))->generate($this->context([
            'pages' => [[
                'identifier' => 'guide',
                'title' => 'Guide',
                'content' => 'x',
                'meta_title' => 'Guide | Beauty',
                'meta_description' => 'All about skincare.',
                'meta_keywords' => 'skin, care',
            ]],
        ]), new NullOutput());
    }

    public function testPageMetaFieldsAreLeftAloneWhenTheEntryOmitsThem(): void
    {
        $page = $this->page();
        $page->expects(self::never())->method('setMetaTitle');
        $page->expects(self::never())->method('setMetaDescription');
        $page->expects(self::never())->method('setMetaKeywords');

        $pageFactory = $this->createMock(PageInterfaceFactory::class);
        $pageFactory->method('create')->willReturn($page);
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('save')->willReturn($page);

        $this->generator($pageFactory, $pageRepository, null, null, $this->tracker([]))->generate($this->context([
            'pages' => [['identifier' => 'guide', 'title' => 'Guide', 'content' => 'x']],
        ]), new NullOutput());
    }

    public function testRerunWidensTrackedPageToViewsAddedSinceTheFirstRun(): void
    {
        $existing = $this->page(['title' => 'Guide', 'content' => 'x'], [1]);
        $existing->expects(self::once())->method('setData')->with('stores', [1, 20])->willReturnSelf();
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('getById')->with('222')->willReturn($existing);
        $pageRepository->expects(self::once())->method('save')->with($existing)->willReturn($existing);

        $this->generator(null, $pageRepository, null, null, $this->tracker([EntityTracker::TYPE_CMS_PAGE . '|guide' => '222']))
            ->generate($this->multiViewContext(['pages' => [['identifier' => 'guide', 'title' => 'Guide', 'content' => 'x']]]), new NullOutput());
    }

    public function testRerunLeavesAPageAssignedToAllViewsAlone(): void
    {
        $existing = $this->page(['title' => 'Guide', 'content' => 'x'], [0]);
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('getById')->with('222')->willReturn($existing);
        $pageRepository->expects(self::never())->method('save');

        $this->generator(null, $pageRepository, null, null, $this->tracker([EntityTracker::TYPE_CMS_PAGE . '|guide' => '222']))
            ->generate($this->multiViewContext(['pages' => [['identifier' => 'guide', 'title' => 'Guide', 'content' => 'x']]]), new NullOutput());
    }

    public function testLocaleBlockVariantsAreSavedWithTheirOwnStoreIds(): void
    {
        $storeIdsByBlock = [];
        $blockFactory = $this->createMock(BlockInterfaceFactory::class);
        $blockFactory->method('create')->willReturnCallback(function () use (&$storeIdsByBlock): Block {
            $block = $this->createMock(Block::class);
            $data = [];
            foreach (['setIdentifier', 'setTitle', 'setContent', 'setIsActive'] as $setter) {
                $block->method($setter)->willReturnSelf();
            }
            $block->method('setData')->willReturnCallback(function (string $key, $value) use ($block, &$data) {
                $data[$key] = $value;
                return $block;
            });
            $block->method('getId')->willReturnCallback(function () use (&$storeIdsByBlock, &$data): string {
                $storeIdsByBlock[] = $data['store_id'] ?? null;
                return '47';
            });

            return $block;
        });
        $blockRepository = $this->createMock(BlockRepositoryInterface::class);
        $blockRepository->method('save')->willReturnArgument(0);

        $context = $this->context(['blocks' => [[
            'identifier' => 'promo',
            'title' => 'Promo',
            'content' => 'x',
            'translations' => ['nl_NL' => ['title' => 'Actie', 'content' => 'y']],
        ]]]);
        $context->setStore(new StoreContext(1, 1, 1, 2, [1], [1 => 'en_IE', 20 => 'nl_NL'], ['nl' => 20]));

        $this->generator(null, null, $blockFactory, $blockRepository, $this->tracker([]))
            ->generate($context, new NullOutput());

        self::assertSame([[1], [20]], $storeIdsByBlock);
    }

    public function testNewPageIsAssignedToEveryRunView(): void
    {
        $page = $this->page([]);
        $page->expects(self::atLeastOnce())->method('setData')->with('stores', [1, 20])->willReturnSelf();
        $pageFactory = $this->createMock(PageInterfaceFactory::class);
        $pageFactory->method('create')->willReturn($page);
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('save')->willReturn($page);

        $this->generator($pageFactory, $pageRepository, null, null, $this->tracker([]))
            ->generate($this->multiViewContext(['pages' => [['identifier' => 'guide', 'title' => 'Guide', 'content' => 'x']]]), new NullOutput());
    }

    public function testRerunWidensTrackedBlockToViewsAddedSinceTheFirstRun(): void
    {
        $existing = $this->block(['title' => 'B', 'content' => 'x'], [1]);
        $existing->expects(self::once())->method('setData')->with('stores', [1, 20])->willReturnSelf();
        $blockRepository = $this->createMock(BlockRepositoryInterface::class);
        $blockRepository->method('getById')->with('47')->willReturn($existing);
        $blockRepository->expects(self::once())->method('save')->with($existing)->willReturn($existing);

        $this->generator(null, null, null, $blockRepository, $this->tracker([EntityTracker::TYPE_CMS_BLOCK . '|b' => '47']))
            ->generate($this->multiViewContext(['blocks' => [['identifier' => 'b', 'title' => 'B', 'content' => 'x']]]), new NullOutput());
    }

    public function testRerunUpdatesTrackedPageTheMerchantLeftAlone(): void
    {
        $hashes = $this->seedPage(['identifier' => 'guide', 'title' => 'Guide', 'content' => 'old']);

        $existing = $this->page(['title' => 'Guide', 'content' => 'old', 'content_heading' => 'Guide']);
        $existing->expects(self::once())->method('setContent')->with('new');
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('getById')->with('222')->willReturn($existing);
        $pageRepository->expects(self::once())->method('save')->with($existing)->willReturn($existing);

        $this->generator(null, $pageRepository, null, null, $this->memoryTracker($hashes))->generate($this->context([
            'pages' => [['identifier' => 'guide', 'title' => 'Guide', 'content' => 'new']],
        ]), new NullOutput());

        self::assertNotSame($this->seedPage(['identifier' => 'guide', 'title' => 'Guide', 'content' => 'old'])['guide'], $hashes['guide']);
        self::assertSame($this->seedPage(['identifier' => 'guide', 'title' => 'Guide', 'content' => 'new'])['guide'], $hashes['guide']);
    }

    public function testRerunKeepsTrackedPageTheMerchantEdited(): void
    {
        $hashes = $this->seedPage(['identifier' => 'guide', 'title' => 'Guide', 'content' => 'old']);
        $before = $hashes;

        $existing = $this->page(['title' => 'Guide', 'content' => 'merchant text', 'content_heading' => 'Guide']);
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('getById')->willReturn($existing);
        $pageRepository->expects(self::never())->method('save');

        $this->generator(null, $pageRepository, null, null, $this->memoryTracker($hashes))->generate($this->context([
            'pages' => [['identifier' => 'guide', 'title' => 'Guide', 'content' => 'new']],
        ]), new NullOutput());

        self::assertSame($before, $hashes);
    }

    public function testRerunNamesTheEditedPageItKept(): void
    {
        $hashes = $this->seedPage(['identifier' => 'guide', 'title' => 'Guide', 'content' => 'old']);
        $existing = $this->page(['title' => 'Guide', 'content' => 'merchant text', 'content_heading' => 'Guide']);
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('getById')->willReturn($existing);
        $output = new BufferedOutput();

        $this->generator(null, $pageRepository, null, null, $this->memoryTracker($hashes))->generate($this->context([
            'pages' => [['identifier' => 'guide', 'title' => 'Guide', 'content' => 'new']],
        ]), $output);

        self::assertStringContainsString('CMS page guide kept: edited since the seed wrote it.', $output->fetch());
    }

    public function testRerunNamesTheUnhashedBlockThatDiffers(): void
    {
        $hashes = ['promo' => null];
        $existing = $this->block(['title' => 'Promo', 'content' => 'merchant text']);
        $blockRepository = $this->createMock(BlockRepositoryInterface::class);
        $blockRepository->method('getById')->willReturn($existing);
        $output = new BufferedOutput();

        $this->generator(null, null, null, $blockRepository, $this->memoryTracker($hashes, '47'))->generate($this->context([
            'blocks' => [['identifier' => 'promo', 'title' => 'Promo', 'content' => 'new']],
        ]), $output);

        self::assertStringContainsString('CMS block promo kept: edited since the seed wrote it.', $output->fetch());
    }

    public function testRerunRecordsHashOfAnUnhashedPageThatAlreadyMatches(): void
    {
        $hashes = ['guide' => null];

        $existing = $this->page(['title' => 'Guide', 'content' => 'same', 'content_heading' => 'Guide']);
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('getById')->willReturn($existing);
        $pageRepository->expects(self::never())->method('save');

        $this->generator(null, $pageRepository, null, null, $this->memoryTracker($hashes))->generate($this->context([
            'pages' => [['identifier' => 'guide', 'title' => 'Guide', 'content' => 'same']],
        ]), new NullOutput());

        self::assertNotNull($hashes['guide']);
        self::assertSame($this->seedPage(['identifier' => 'guide', 'title' => 'Guide', 'content' => 'same'])['guide'], $hashes['guide']);
    }

    public function testRerunUpdatesTrackedBlockTheMerchantLeftAlone(): void
    {
        $hashes = ['promo' => null];
        $block = $this->block([]);
        $blockRepository = $this->createMock(BlockRepositoryInterface::class);
        $blockRepository->method('save')->willReturn($block);
        $blockFactory = $this->createMock(BlockInterfaceFactory::class);
        $blockFactory->method('create')->willReturn($block);
        $this->generator(null, null, $blockFactory, $blockRepository, $this->memoryTracker($hashes, '47'))->generate($this->context([
            'blocks' => [['identifier' => 'promo', 'title' => 'Promo', 'content' => 'old']],
        ]), new NullOutput());

        $existing = $this->block(['title' => 'Promo', 'content' => 'old']);
        $existing->expects(self::once())->method('setContent')->with('new');
        $blockRepository = $this->createMock(BlockRepositoryInterface::class);
        $blockRepository->method('getById')->with('47')->willReturn($existing);
        $blockRepository->expects(self::once())->method('save')->with($existing)->willReturn($existing);

        $this->generator(null, null, null, $blockRepository, $this->memoryTracker($hashes, '47'))->generate($this->context([
            'blocks' => [['identifier' => 'promo', 'title' => 'Promo', 'content' => 'new']],
        ]), new NullOutput());
    }

    /**
     * Creates a page on an empty shop and returns the hashes the tracker kept, keyed by natural key.
     *
     * @param array<string, mixed> $entry
     * @return array<string, string|null>
     */
    private function seedPage(array $entry): array
    {
        $hashes = [];
        $page = $this->page([]);
        $pageFactory = $this->createMock(PageInterfaceFactory::class);
        $pageFactory->method('create')->willReturn($page);
        $pageRepository = $this->createMock(PageRepositoryInterface::class);
        $pageRepository->method('save')->willReturn($page);

        $this->generator($pageFactory, $pageRepository, null, null, $this->memoryTracker($hashes))
            ->generate($this->context(['pages' => [$entry]]), new NullOutput());

        return $hashes;
    }

    /**
     * A tracker backed by an array: a key present in $hashes is tracked under $id with that hash.
     *
     * @param array<string, string|null> $hashes natural key => content hash, written through
     * @param string $id
     * @return EntityTracker&MockObject
     */
    private function memoryTracker(array &$hashes, string $id = '222'): EntityTracker
    {
        $tracker = $this->createMock(EntityTracker::class);
        $tracker->method('findEntityId')->willReturnCallback(
            static function (string $profile, string $type, string $key) use (&$hashes, $id): ?string {
                return array_key_exists($key, $hashes) ? $id : null;
            }
        );
        $tracker->method('record')->willReturnCallback(
            static function (string $run, string $profile, string $type, string $entityId, string $key) use (&$hashes): void {
                $hashes[$key] ??= null;
            }
        );
        $tracker->method('contentHash')->willReturnCallback(
            static fn (string $profile, string $type, string $key): ?string => $hashes[$key] ?? null
        );
        $tracker->method('saveContentHash')->willReturnCallback(
            static function (string $profile, string $type, string $key, string $hash) use (&$hashes): void {
                $hashes[$key] = $hash;
            }
        );

        return $tracker;
    }

    /**
     * @param array<string, string> $values field => value the block holds
     * @param int[] $storeIds views the block is assigned to
     * @return Block&MockObject
     */
    private function block(array $values, array $storeIds = [0]): Block
    {
        $block = $this->createMock(Block::class);
        $block->method('getData')->with('store_id')->willReturn($storeIds);
        foreach (['setIdentifier', 'setTitle', 'setContent', 'setIsActive', 'setData'] as $setter) {
            $block->method($setter)->willReturnSelf();
        }
        $block->method('getId')->willReturn('47');
        $block->method('getTitle')->willReturn($values['title'] ?? null);
        $block->method('getContent')->willReturn($values['content'] ?? null);

        return $block;
    }

    /**
     * @param array<string, string>|null $values field => value the page holds, null to leave getters free
     * @param int[] $storeIds views the page is assigned to
     * @return Page&MockObject
     */
    private function page(?array $values = null, array $storeIds = [0]): Page
    {
        $page = $this->createMock(Page::class);
        $page->method('getData')->with('store_id')->willReturn($storeIds);
        foreach (['setIdentifier', 'setTitle', 'setContent', 'setContentHeading', 'setPageLayout', 'setIsActive', 'setMetaTitle', 'setMetaDescription', 'setMetaKeywords'] as $setter) {
            $page->method($setter)->willReturnSelf();
        }
        $page->method('setData')->willReturnSelf();
        if ($values !== null) {
            $page->method('getId')->willReturn('222');
            $page->method('getTitle')->willReturn($values['title'] ?? null);
            $page->method('getContent')->willReturn($values['content'] ?? null);
            $page->method('getContentHeading')->willReturn($values['content_heading'] ?? null);
            $page->method('getPageLayout')->willReturn($values['layout'] ?? '1column');
        }

        return $page;
    }

    /**
     * @param array<string, string> $tracked
     * @return EntityTracker&MockObject
     */
    private function tracker(array $tracked): EntityTracker
    {
        $tracker = $this->createMock(EntityTracker::class);
        $tracker->method('findEntityId')->willReturnCallback(
            fn (string $profile, string $type, string $key): ?string => $tracked[$type . '|' . $key] ?? null
        );

        return $tracker;
    }

    private function generator(
        ?PageInterfaceFactory $pageFactory,
        ?PageRepositoryInterface $pageRepository,
        ?BlockInterfaceFactory $blockFactory,
        ?BlockRepositoryInterface $blockRepository,
        EntityTracker $tracker,
        ?ContentAssetLookupGuard $guard = null
    ): CmsGenerator {
        return new CmsGenerator(
            $pageFactory ?? $this->createStub(PageInterfaceFactory::class),
            $pageRepository ?? $this->createStub(PageRepositoryInterface::class),
            $blockFactory ?? $this->createStub(BlockInterfaceFactory::class),
            $blockRepository ?? $this->createStub(BlockRepositoryInterface::class),
            $tracker,
            $guard ?? new ContentAssetLookupGuard()
        );
    }

    /** @param array<string, mixed> $cms */
    private function multiViewContext(array $cms): RunContext
    {
        $context = $this->context($cms);
        $context->setStore(new StoreContext(1, 1, 1, 2, [1], [1 => 'en_IE', 20 => 'en_IE'], ['nl' => 20]));

        return $context;
    }

    /** @param array<string, mixed> $cms */
    private function context(array $cms): RunContext
    {
        $profile = new Profile(['code' => 'beauty', 'cms' => $cms], '/srv/seed/beauty');

        return new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
    }
}

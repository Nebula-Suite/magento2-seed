<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Plugin;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterface;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\CmsGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Siteation\Seed\Plugin\ResolveCmsReferences;
use Symfony\Component\Console\Output\BufferedOutput;

class ResolveCmsReferencesTest extends TestCase
{
    public function testReplacesCategoryAndProductReferencesWithIds(): void
    {
        $page = $this->page('home', '{"category":"@category:tools/drills","product":"@product:SKU-1"}');
        $pages = $this->createMock(PageRepositoryInterface::class);
        $pages->method('getById')->willReturn($page);
        $pages->expects(self::once())->method('save')->with($page);

        $this->plugin($pages, $this->createStub(BlockRepositoryInterface::class), ['demo'], [
            [EntityTracker::TYPE_CMS_PAGE, [['entity_id' => '5', 'natural_key' => 'home']]],
        ])->afterGenerate($this->createStub(CmsGenerator::class), null, $this->context('demo'), new BufferedOutput());

        self::assertSame('{"category":12,"product":34}', $page->getContent());
    }

    public function testRefreshesTheHashOfPagesAndBlocksTheSeedLastWrote(): void
    {
        $page = $this->page('home', '{"product":"@product:SKU-1"}');
        $pages = $this->createStub(PageRepositoryInterface::class);
        $pages->method('getById')->willReturn($page);
        $block = $this->block('promo', '{"id":"@product:SKU-1"}');
        $blocks = $this->createStub(BlockRepositoryInterface::class);
        $blocks->method('getById')->willReturn($block);
        $hashes = new \ArrayObject([
            EntityTracker::TYPE_CMS_PAGE . '|home' => CmsGenerator::pageHash($page),
            EntityTracker::TYPE_CMS_BLOCK . '|promo' => CmsGenerator::blockHash($block),
        ]);

        $this->plugin($pages, $blocks, ['demo'], [
            [EntityTracker::TYPE_CMS_PAGE, [['entity_id' => '5', 'natural_key' => 'home']]],
            [EntityTracker::TYPE_CMS_BLOCK, [['entity_id' => '6', 'natural_key' => 'promo']]],
        ], $hashes)->afterGenerate($this->createStub(CmsGenerator::class), null, $this->context('demo'), new BufferedOutput());

        self::assertSame(CmsGenerator::pageHash($page), $hashes[EntityTracker::TYPE_CMS_PAGE . '|home']);
        self::assertSame(CmsGenerator::blockHash($block), $hashes[EntityTracker::TYPE_CMS_BLOCK . '|promo']);
    }

    public function testKeepsTheHashOfAPageSomeoneElseEdited(): void
    {
        $page = $this->page('home', '{"product":"@product:SKU-1"}');
        $pages = $this->createStub(PageRepositoryInterface::class);
        $pages->method('getById')->willReturn($page);
        $hashes = new \ArrayObject([EntityTracker::TYPE_CMS_PAGE . '|home' => 'seeded-before-the-edit']);

        $this->plugin($pages, $this->createStub(BlockRepositoryInterface::class), ['demo'], [
            [EntityTracker::TYPE_CMS_PAGE, [['entity_id' => '5', 'natural_key' => 'home']]],
        ], $hashes)->afterGenerate($this->createStub(CmsGenerator::class), null, $this->context('demo'), new BufferedOutput());

        self::assertSame('seeded-before-the-edit', $hashes[EntityTracker::TYPE_CMS_PAGE . '|home']);
    }

    public function testResolvesReferencesInBlocksToo(): void
    {
        $block = $this->block('promo', '{"id":"@product:SKU-1"}');
        $blocks = $this->createMock(BlockRepositoryInterface::class);
        $blocks->method('getById')->willReturn($block);
        $blocks->expects(self::once())->method('save')->with($block);

        $this->plugin($this->createStub(PageRepositoryInterface::class), $blocks, ['demo'], [
            [EntityTracker::TYPE_CMS_BLOCK, [['entity_id' => '9', 'natural_key' => 'promo']]],
        ])->afterGenerate($this->createStub(CmsGenerator::class), null, $this->context('demo'), new BufferedOutput());

        self::assertSame('{"id":34}', $block->getContent());
    }

    public function testSkipsContentWithoutReferences(): void
    {
        $pages = $this->createMock(PageRepositoryInterface::class);
        $pages->method('getById')->willReturn($this->page('about', '<p>Plain</p>'));
        $pages->expects(self::never())->method('save');

        $this->plugin($pages, $this->createStub(BlockRepositoryInterface::class), ['demo'], [
            [EntityTracker::TYPE_CMS_PAGE, [['entity_id' => '5', 'natural_key' => 'about']]],
        ])->afterGenerate($this->createStub(CmsGenerator::class), null, $this->context('demo'), new BufferedOutput());
    }

    public function testUnresolvedReferenceFailsTheRun(): void
    {
        $pages = $this->createStub(PageRepositoryInterface::class);
        $pages->method('getById')->willReturn($this->page('home', '"@product:MISSING"'));

        $plugin = $this->plugin($pages, $this->createStub(BlockRepositoryInterface::class), ['demo'], [
            [EntityTracker::TYPE_CMS_PAGE, [['entity_id' => '5', 'natural_key' => 'home']]],
        ]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('@product:MISSING');
        $plugin->afterGenerate($this->createStub(CmsGenerator::class), null, $this->context('demo'), new BufferedOutput());
    }

    public function testLeavesProfilesWithoutAnEntryAlone(): void
    {
        $tracker = $this->createMock(EntityTracker::class);
        $tracker->expects(self::never())->method('entriesOfType');
        $plugin = new ResolveCmsReferences(
            $tracker,
            $this->createStub(PageRepositoryInterface::class),
            $this->createStub(BlockRepositoryInterface::class),
            $this->createStub(ResourceConnection::class),
            ['demo']
        );

        $result = $plugin->afterGenerate(
            $this->createStub(CmsGenerator::class),
            'kept',
            $this->context('other'),
            new BufferedOutput()
        );

        self::assertSame('kept', $result);
    }

    /**
     * @param array<int, array{0:string, 1:array}> $entries Tracked entries per entity type.
     * @param \ArrayObject<string, string>|null $hashes "<type>|<natural key>" => content hash, written through
     */
    private function plugin(
        PageRepositoryInterface $pages,
        BlockRepositoryInterface $blocks,
        array $profiles,
        array $entries,
        ?\ArrayObject $hashes = null
    ): ResolveCmsReferences {
        $hashes ??= new \ArrayObject();
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entriesOfType')->willReturnCallback(
            static function (string $profile, string $type) use ($entries): array {
                foreach ($entries as [$entryType, $rows]) {
                    if ($entryType === $type) {
                        return $rows;
                    }
                }

                return [];
            }
        );
        $tracker->method('contentHash')->willReturnCallback(
            static fn (string $profile, string $type, string $key): ?string => $hashes[$type . '|' . $key] ?? null
        );
        $tracker->method('saveContentHash')->willReturnCallback(
            static function (string $profile, string $type, string $key, string $hash) use ($hashes): void {
                $hashes[$type . '|' . $key] = $hash;
            }
        );
        $tracker->method('findEntityId')->willReturnMap([
            ['demo', EntityTracker::TYPE_CATEGORY, '/tools/drills', '12'],
            ['demo', EntityTracker::TYPE_PRODUCT, 'SKU-1', '34'],
        ]);

        return new ResolveCmsReferences(
            $tracker,
            $pages,
            $blocks,
            $this->createStub(ResourceConnection::class),
            $profiles
        );
    }

    private function page(string $identifier, string $content): PageInterface
    {
        $page = $this->createStub(PageInterface::class);
        $page->method('getIdentifier')->willReturn($identifier);
        $page->method('getContent')->willReturnCallback(static function () use (&$content): string {
            return $content;
        });
        $page->method('setContent')->willReturnCallback(static function (string $new) use (&$content, $page) {
            $content = $new;

            return $page;
        });

        return $page;
    }

    private function block(string $identifier, string $content): BlockInterface
    {
        $block = $this->createStub(BlockInterface::class);
        $block->method('getIdentifier')->willReturn($identifier);
        $block->method('getContent')->willReturnCallback(static function () use (&$content): string {
            return $content;
        });
        $block->method('setContent')->willReturnCallback(static function (string $new) use (&$content, $block) {
            $content = $new;

            return $block;
        });

        return $block;
    }

    private function context(string $code): RunContext
    {
        return new RunContext('run', 1, new Profile(['code' => $code]), '2026-10-01', new SeededRandom(1));
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\MenuGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class MenuGeneratorTest extends TestCase
{
    private const TRACKED = [
        EntityTracker::TYPE_CATEGORY . '|/skincare' => '179',
        EntityTracker::TYPE_CATEGORY . '|/skincare/cleansers' => '180',
        EntityTracker::TYPE_CMS_PAGE . '|beauty-journal' => '61',
        EntityTracker::TYPE_CMS_PAGE . '|beauty-journal:en_IE' => '62',
        EntityTracker::TYPE_CMS_BLOCK . '|skincare-promo' => '47',
    ];

    /** @var array<int, array{string, array<string, mixed>}> */
    private array $inserts = [];

    /** @var array<int, array{string, string}> */
    private array $tracked = [];

    public function testResolvesNaturalKeysIntoTheBuilderShapeAndLinksTheStoreView(): void
    {
        $context = $this->context([
            'title' => 'Beauty Navigation',
            'items' => [
                ['type' => 'cms_page', 'title' => 'New & Noted', 'page' => 'beauty-journal'],
                ['type' => 'category', 'title' => 'Skincare', 'category' => 'skincare', 'children' => [
                    ['type' => 'label', 'title' => 'Shop by routine', 'children' => [
                        ['type' => 'category', 'title' => 'Cleansers', 'category' => 'skincare/cleansers'],
                    ]],
                    ['type' => 'custom_url', 'title' => 'Dry Skin', 'url' => '/skincare.html', 'filter' => ['skin_type' => 'Dry']],
                    ['type' => 'static_block', 'title' => 'Promo', 'block' => 'skincare-promo'],
                ]],
            ],
        ]);
        $context->setStore(new StoreContext(1, 4, 38, 50));

        $this->generator()->generate($context, new NullOutput());

        [$table, $menu] = $this->inserts[0];
        self::assertSame('siteation_nebula_menu', $table);
        self::assertSame('main_menu', $menu['identifier']);
        self::assertSame('Beauty Navigation', $menu['title']);
        $tree = json_decode($menu['json_structure'], true);
        self::assertSame(['1', 'cms_page', '61'], [$tree[0]['id'], $tree[0]['type'], $tree[0]['page_id']]);
        self::assertSame('179', $tree[1]['category_id']);
        self::assertSame(['3', 'label', ''], [$tree[1]['children'][0]['id'], $tree[1]['children'][0]['type'], $tree[1]['children'][0]['category_id']]);
        self::assertSame('180', $tree[1]['children'][0]['children'][0]['category_id']);
        self::assertSame('/skincare.html?skin_type=2133', $tree[1]['children'][1]['url']);
        self::assertSame('47', $tree[1]['children'][2]['block_id']);
        self::assertSame([], $tree[1]['children'][2]['children']);
        self::assertSame(
            ['siteation_nebula_menu_store', [['entity_id' => 17, 'store_id' => 38]]],
            $this->inserts[1]
        );
        self::assertSame([[EntityTracker::TYPE_MENU, 'main_menu']], $this->tracked);
    }

    public function testPassesHeaderTextAndLayoutThroughAndOmitsThemWhenAbsent(): void
    {
        $context = $this->context(['items' => [
            ['type' => 'category', 'title' => 'Skincare', 'category' => 'skincare', 'header_text' => 'Shop skincare', 'layout' => 'mega'],
            ['type' => 'cms_page', 'title' => 'Journal', 'page' => 'beauty-journal'],
        ]]);
        $context->setStore(new StoreContext(1, 4, 38, 50));

        $this->generator()->generate($context, new NullOutput());

        $tree = json_decode($this->inserts[0][1]['json_structure'], true);
        self::assertSame(['Shop skincare', 'mega'], [$tree[0]['header_text'], $tree[0]['layout']]);
        self::assertArrayNotHasKey('image', $tree[0]);
        self::assertArrayNotHasKey('header_text', $tree[1]);
        self::assertArrayNotHasKey('layout', $tree[1]);
    }

    public function testBuildsOneMenuPerLocaleWithTheLocalePageVariant(): void
    {
        $context = $this->context(['items' => [['type' => 'cms_page', 'title' => 'Journal', 'page' => 'beauty-journal']]]);
        $context->setStore(new StoreContext(1, 4, 38, 50, [1], [38 => 'en_US', 39 => 'en_IE']));

        $this->generator()->generate($context, new NullOutput());

        $pageIds = [];
        foreach ($this->inserts as [$table, $row]) {
            if ($table === 'siteation_nebula_menu') {
                $pageIds[] = json_decode($row['json_structure'], true)[0]['page_id'];
            }
        }
        self::assertSame(['61', '62'], $pageIds);
        self::assertSame([[EntityTracker::TYPE_MENU, 'main_menu:en_US'], [EntityTracker::TYPE_MENU, 'main_menu:en_IE']], $this->tracked);
    }

    public function testRefusesANodeThisProfileDidNotCreate(): void
    {
        $context = $this->context(['items' => [['type' => 'category', 'title' => 'Gone', 'category' => 'nails']]]);
        $context->setStore(new StoreContext(1, 4, 38, 50));

        $this->expectExceptionMessage('category "/nails", which this profile did not create');
        $this->generator()->generate($context, new NullOutput());
    }

    public function testRefusesWithoutOwnStoreView(): void
    {
        $this->expectExceptionMessage('own store view');
        $this->generator()->generate($this->context(['items' => []]), new NullOutput());
    }

    private function generator(): MenuGenerator
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'join', 'where', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }

        $connection = $this->createStub(Mysql::class);
        $connection->method('isTableExists')->willReturn(true);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn(false);
        $connection->method('lastInsertId')->willReturn('17');
        $connection->method('insert')->willReturnCallback(function (string $table, array $row): int {
            $this->inserts[] = [$table, $row];
            return 1;
        });
        $connection->method('insertOnDuplicate')->willReturnCallback(function (string $table, array $rows): int {
            $this->inserts[] = [$table, $rows];
            return 1;
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('findEntityId')->willReturnCallback(
            fn (string $profile, string $type, string $key): ?string => self::TRACKED[$type . '|' . $key] ?? null
        );
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key): void {
                $this->tracked[] = [$type, $key];
            }
        );

        $source = $this->createStub(AbstractSource::class);
        $source->method('getOptionId')->willReturnMap([['Dry', '2133']]);
        $attribute = $this->createStub(AbstractAttribute::class);
        $attribute->method('getId')->willReturn(170);
        $attribute->method('getSource')->willReturn($source);
        $eav = $this->createStub(EavConfig::class);
        $eav->method('getAttribute')->willReturn($attribute);

        return new MenuGenerator($resource, $tracker, $eav, new Json(), $this->createStub(CacheInterface::class), $this->createStub(Filesystem::class));
    }

    /** @param array<string, mixed> $menu */
    private function context(array $menu): RunContext
    {
        $profile = new Profile(['code' => 'beauty', 'menu' => $menu], '/srv/seed/beauty');

        return new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
    }
}

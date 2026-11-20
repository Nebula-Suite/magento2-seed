<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\ViewTranslationGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Siteation\Seed\Model\Translation\StoreValues;
use Siteation\Seed\Model\Translation\TranslationSnapshot;
use Symfony\Component\Console\Output\BufferedOutput;

class ViewTranslationGeneratorTest extends TestCase
{
    /** @var array<string, string> "entity:id@store:field" => value */
    private array $rows = [];
    /** @var array<string, array{id: int, value: string}> "kind:owner@store" => label row */
    private array $labels = [];
    /** @var array<string, array<string, string>> */
    private array $snapshot = [];
    /** @var array<int, array{string, string, string}> type, entity id, natural key */
    private array $recorded = [];

    private const FILES = [
        'nl_NL' => [
            'products' => ['SKU-1' => ['name' => 'Lamp NL', 'description' => '<p>Mooi</p>']],
            'categories' => ['living' => ['name' => 'Wonen']],
            'attributes' => ['material' => ['label' => 'Materiaal', 'options' => ['Oak' => 'Eiken']]],
        ],
        'de_DE' => ['products' => ['SKU-1' => ['name' => 'Lampe']]],
    ];

    public function testWritesEachLocaleAtItsOwnViewsOnly(): void
    {
        $this->seed();

        self::assertSame([
            'product:5@20:name' => 'Lamp NL',
            'product:5@20:description' => '<p>Mooi</p>',
            'category:40@20:name' => 'Wonen',
            'product:5@30:name' => 'Lampe',
        ], $this->rows);
        self::assertSame('Materiaal', $this->labels['attribute:90@20']['value']);
        self::assertSame('Eiken', $this->labels['option:91@20']['value']);
        self::assertArrayNotHasKey('option:91@1', $this->labels);
        self::assertSame([
            [EntityTracker::TYPE_ATTRIBUTE_STORE_LABEL, '1', 'material@20'],
            [EntityTracker::TYPE_OPTION_STORE_LABEL, '2', 'material/Oak@20'],
        ], $this->recorded);
    }

    public function testSecondRunChangesNothing(): void
    {
        $this->seed();
        self::assertStringContainsString('0 store view value(s) written', $this->seed());
    }

    public function testKeepsAViewValueTheMerchantEdited(): void
    {
        $this->seed();
        $this->rows['product:5@20:name'] = 'Eigen naam';
        $this->labels['option:91@20']['value'] = 'Eik';

        $files = self::FILES;
        $files['nl_NL']['products']['SKU-1']['name'] = 'Lamp NL nieuw';
        $files['nl_NL']['products']['SKU-1']['description'] = '<p>Nieuw</p>';
        $files['nl_NL']['attributes']['material']['options']['Oak'] = 'Eikenhout';
        $this->seed($files);

        self::assertSame('Eigen naam', $this->rows['product:5@20:name']);
        self::assertSame('<p>Nieuw</p>', $this->rows['product:5@20:description']);
        self::assertSame('Eik', $this->labels['option:91@20']['value']);
    }

    public function testSkipsUrlKeysUnlessTheProfileTranslatesThem(): void
    {
        $files = ['nl_NL' => ['products' => ['SKU-1' => ['url_key' => 'lamp-nl']]]];
        $this->seed($files);
        self::assertSame([], $this->rows);

        $this->seed($files, true);
        self::assertSame(['product:5@20:url_key' => 'lamp-nl'], $this->rows);
    }

    public function testResolvesBareUrlKeysOnlyWhenUnique(): void
    {
        $ids = ['/women/shoes' => 1, '/men/shoes' => 2, '/men' => 3];
        self::assertNull(ViewTranslationGenerator::resolveCategory('shoes', $ids));
        self::assertSame(2, ViewTranslationGenerator::resolveCategory('men/shoes', $ids));
        self::assertSame(3, ViewTranslationGenerator::resolveCategory('men', $ids));
        self::assertNull(ViewTranslationGenerator::resolveCategory('kids', $ids));
    }

    /** @param array<string, mixed>|null $files */
    private function seed(?array $files = null, bool $urlKeys = false): string
    {
        $profile = new Profile(['code' => 'qa', 'i18n' => $files ?? self::FILES, 'translate_url_keys' => $urlKeys]);
        $context = new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
        $context->setStore(new StoreContext(1, 1, 1, 2, [1], [1 => 'en_IE', 20 => 'nl_NL', 30 => 'de_DE']));
        $output = new BufferedOutput();
        $this->generator()->generate($context, $output);

        return $output->fetch();
    }

    private function generator(): ViewTranslationGenerator
    {
        $values = $this->createStub(StoreValues::class);
        $values->method('productIds')->willReturn(['SKU-1' => 5]);
        $values->method('attributeId')->willReturnCallback(fn (string $code): ?int => $code === 'material' ? 90 : null);
        $values->method('optionIds')->willReturn(['Oak' => 91]);
        $values->method('read')->willReturnCallback(function (string $entity, int $id, int $store, array $codes): array {
            $found = [];
            foreach ($codes as $code) {
                if (isset($this->rows["$entity:$id@$store:$code"])) {
                    $found[$code] = $this->rows["$entity:$id@$store:$code"];
                }
            }
            return $found;
        });
        $values->method('write')->willReturnCallback(function (string $entity, int $id, int $store, array $values): void {
            foreach ($values as $code => $value) {
                $this->rows["$entity:$id@$store:$code"] = $value;
            }
        });
        $values->method('readLabel')->willReturnCallback(
            fn (string $kind, int $owner, int $store): ?array => $this->labels["$kind:$owner@$store"] ?? null
        );
        $values->method('writeLabel')->willReturnCallback(function (string $kind, int $owner, int $store, string $value): int {
            $id = $this->labels["$kind:$owner@$store"]['id'] ?? count($this->labels) + 1;
            $this->labels["$kind:$owner@$store"] = ['id' => $id, 'value' => $value];
            return $id;
        });

        $snapshot = $this->createStub(TranslationSnapshot::class);
        $snapshot->method('get')->willReturnCallback(fn (): array => $this->snapshot);
        $snapshot->method('save')->willReturnCallback(function (string $profile, array $values): void {
            $this->snapshot = $values;
        });

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entriesOfType')->willReturn([
            ['entity_type' => EntityTracker::TYPE_CATEGORY, 'entity_id' => '40', 'natural_key' => '/living'],
        ]);
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key): void {
                $this->recorded[] = [$type, $id, $key];
            }
        );

        return new ViewTranslationGenerator($values, $snapshot, $tracker);
    }
}

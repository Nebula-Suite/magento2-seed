<?php

declare(strict_types=1);

namespace Nebula\Seed\Test\Unit\Generator;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nebula\Seed\Model\Activation\ActivationValues;
use Nebula\Seed\Model\Activation\AppliedSnapshot;
use Nebula\Seed\Model\Generator\ActivationGenerator;
use Nebula\Seed\Model\Generator\ConfigGenerator;
use Nebula\Seed\Model\Generator\UrlSuffixGenerator;
use Nebula\Seed\Model\Profile\Profile;
use Nebula\Seed\Model\Random\SeededRandom;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Run\StoreContext;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Runs the config writing phases in the order etc/di.xml wires them, and records the URL suffixes
 * Magento would read while it builds category and product rewrites.
 */
class UrlSuffixGeneratorTest extends TestCase
{
    private const CATEGORY = 'catalog/seo/category_url_suffix';
    private const PRODUCT = 'catalog/seo/product_url_suffix';

    /** @var array<string, string> "scopeId/path" => value written to the database */
    private array $written = [];

    /** @var array<string, string> "scopeId/path" => value the running process reads */
    private array $loaded = [];

    /** @var string[] */
    private array $tracked = [];

    private int $reinits = 0;

    /** @return array<string, array{string, string}> phase that builds the rewrites, suffix it reads */
    public static function rewritePhases(): array
    {
        return [
            'categories' => ['categories', self::CATEGORY],
            'products' => ['catalog', self::PRODUCT],
        ];
    }

    #[DataProvider('rewritePhases')]
    public function testAnEmptySuffixIsInForceWhenRewritesAreBuilt(string $phase, string $path): void
    {
        $seen = $this->seed(['activation' => ['config' => [$path => '']]]);

        self::assertSame(['7/' . $path => ''], $seen[$phase]);
        self::assertContains('stores/7/' . $path, $this->tracked);
    }

    #[DataProvider('rewritePhases')]
    public function testEachExtraViewGetsItsOwnSuffixInTime(string $phase, string $path): void
    {
        $seen = $this->seed(
            ['activation' => ['config' => [$path => ''], 'views' => ['nl' => ['config' => [$path => '.htm']]]]],
            ['nl' => 20, 'be' => 21]
        );

        self::assertSame(['7/' . $path => '', '20/' . $path => '.htm', '21/' . $path => ''], $seen[$phase]);
        self::assertContains('stores/20/' . $path, $this->tracked);
    }

    #[DataProvider('rewritePhases')]
    public function testASuffixFromTheConfigSectionIsReadInTime(string $phase, string $path): void
    {
        $seen = $this->seed(['config' => ['values' => [$path => '']]]);

        self::assertSame(['7/' . $path => ''], $seen[$phase]);
    }

    public function testActivationWinsOverTheConfigSection(): void
    {
        $seen = $this->seed([
            'config' => ['values' => [self::CATEGORY => '.htm']],
            'activation' => ['config' => [self::CATEGORY => '']],
        ]);

        self::assertSame(['7/' . self::CATEGORY => ''], $seen['categories']);
    }

    public function testAProfileWithoutASuffixWritesAndReloadsNothing(): void
    {
        $seen = $this->seed(['activation' => ['config' => ['catalog/frontend/grid_per_page' => '24']]]);

        self::assertSame([], $seen['categories']);
        self::assertSame([], $seen['catalog']);
        self::assertSame(0, $this->reinits);
        self::assertSame(['stores/7/catalog/frontend/grid_per_page'], $this->tracked);
    }

    /**
     * @param array<string, mixed> $sections profile sections
     * @param array<string, int> $extraViews view code => id
     * @return array<string, array<string, string>> phase name => suffix rows loaded when it runs
     */
    private function seed(array $sections, array $extraViews = []): array
    {
        $writer = $this->createStub(WriterInterface::class);
        $writer->method('save')->willReturnCallback(
            function (string $path, string $value, string $scope, int $scopeId): void {
                $this->written[$scopeId . '/' . $path] = $value;
            }
        );
        $reinitable = $this->createStub(ReinitableConfigInterface::class);
        $reinitable->method('reinit')->willReturnCallback(function () use ($reinitable) {
            $this->loaded = $this->written;
            $this->reinits++;

            return $reinitable;
        });
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id): void {
                $this->tracked[] = $id;
            }
        );
        $values = new ActivationValues($this->createStub(ThemeProviderInterface::class));
        $snapshot = $this->createStub(AppliedSnapshot::class);
        $phases = [
            ConfigGenerator::class => new ConfigGenerator(
                $writer,
                $this->createStub(ResourceConnection::class),
                $tracker,
                $snapshot
            ),
            UrlSuffixGenerator::class => new UrlSuffixGenerator($writer, $values, $tracker, $reinitable),
            ActivationGenerator::class => new ActivationGenerator(
                $writer,
                $values,
                $tracker,
                $this->createStub(StoreManagerInterface::class),
                $snapshot
            ),
        ];

        $context = new RunContext(
            'run-1',
            1,
            new Profile(['code' => 'demo'] + $sections, '/srv/seed/demo'),
            '2026-01-01',
            new SeededRandom(1)
        );
        $context->setStore(new StoreContext(1, 4, 7, 50, [1], [], $extraViews));

        $seen = [];
        foreach ($this->pipeline() as $name => $class) {
            if (isset($phases[$class])) {
                $phases[$class]->generate($context, new NullOutput());
                continue;
            }
            $seen[$name] = array_filter(
                $this->loaded,
                static fn (string $key): bool => str_ends_with($key, '_url_suffix'),
                ARRAY_FILTER_USE_KEY
            );
        }

        return $seen;
    }

    /** @return array<string, string> phase name => class, in run order */
    private function pipeline(): array
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/di.xml');
        $items = $xml->xpath(
            '//type[@name="Nebula\Seed\Model\Generator\GeneratorPool"]//argument[@name="generators"]/item'
        );
        $pipeline = [];
        foreach ($items as $item) {
            $pipeline[(string) $item['name']] = trim((string) $item);
        }

        return $pipeline;
    }
}

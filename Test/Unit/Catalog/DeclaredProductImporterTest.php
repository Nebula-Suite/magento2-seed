<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Catalog;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Filesystem\Directory\ReadFactory;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\Source\Csv;
use Magento\ImportExport\Model\Import\Source\CsvFactory;
use Magento\ImportExport\Model\ImportFactory;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Catalog\DeclaredProductImporter;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Profile\ProfileValidator;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Siteation\Seed\Test\Unit\TempDir;
use Symfony\Component\Console\Output\NullOutput;

class DeclaredProductImporterTest extends TestCase
{
    use TempDir;

    private const LONG_IMAGE = '/f/x/fixture-product-with-a-very-long-descriptive-image-file-name-front.webp';

    /** @var array<int, array{string, string, string}> type, entity id, natural key */
    private array $recorded = [];

    /** @var array<int, array{string, mixed}> table, where */
    private array $deleted = [];

    private string $profileDir;

    protected function setUp(): void
    {
        $this->recorded = [];
        $this->deleted = [];
        $this->profileDir = $this->tempDir();
    }

    public function testTracksSkusBeforeImportAndCreatedEntitiesWhenImportDies(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops"', 'FX-2,"Fixture Root/Tops/Tees"']);
        $import = $this->createStub(Import::class);
        $import->method('validateSource')->willReturn(true);
        $import->method('importSource')->willThrowException(new \RuntimeException('killed mid import'));

        try {
            $this->importer($import)->import($this->context(true), ['mode' => 'declared'], new NullOutput());
            self::fail('The import failure must reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('killed mid import', $e->getMessage());
        }

        self::assertSame([
            [EntityTracker::TYPE_PRODUCT, '', 'FX-1'],
            [EntityTracker::TYPE_PRODUCT, '', 'FX-2'],
            [EntityTracker::TYPE_PRODUCT, '11', 'FX-1'],
            [EntityTracker::TYPE_PRODUCT, '12', 'FX-2'],
            [EntityTracker::TYPE_CATEGORY, '7', 'import:7'],
            [EntityTracker::TYPE_MEDIA_FILE, sha1(self::LONG_IMAGE), self::LONG_IMAGE],
        ], $this->recorded);
        self::assertGreaterThan(64, strlen(self::LONG_IMAGE));
    }

    public function testDeletesOnlyTheImportDataRowsThisRunAdded(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops"']);
        $import = $this->createStub(Import::class);
        $import->method('validateSource')->willReturn(true);
        $import->method('importSource')->willThrowException(new \RuntimeException('killed mid import'));

        try {
            $this->importer($import)->import($this->context(true), ['mode' => 'declared'], new NullOutput());
        } catch (\RuntimeException) {
        }

        self::assertSame(
            [['importexport_importdata', ['id > ?' => 40, 'is_processed = ?' => 1]]],
            $this->deleted
        );
    }

    public function testTracksCreatedEntitiesAndKeepsTheImportErrorWhenTheImportDataDeleteFails(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops"', 'FX-2,"Fixture Root/Tops/Tees"']);
        $import = $this->createStub(Import::class);
        $import->method('validateSource')->willReturn(true);
        $import->method('importSource')->willThrowException(new \RuntimeException('killed mid import'));

        try {
            $this->importer($import, new \RuntimeException('lock wait timeout'))
                ->import($this->context(true), ['mode' => 'declared'], new NullOutput());
            self::fail('The import failure must reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('killed mid import', $e->getMessage());
        }

        self::assertContains([EntityTracker::TYPE_PRODUCT, '11', 'FX-1'], $this->recorded);
        self::assertContains([EntityTracker::TYPE_PRODUCT, '12', 'FX-2'], $this->recorded);
    }

    public function testRefusesCategoryPathsOutsideTheProfileRoot(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops,Default Category/Sale"']);
        $import = $this->createMock(Import::class);
        $import->expects(self::never())->method('importSource');

        $this->expectExceptionMessage('1 CSV category paths do not start with the profile root "Fixture Root"');
        try {
            $this->importer($import)->import($this->context(true), ['mode' => 'declared'], new NullOutput());
        } finally {
            self::assertSame([], $this->recorded);
        }
    }

    public function testRefusesAProfileWithoutItsOwnStore(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops"']);

        $this->expectExceptionMessage('Declared products need the profile to create its own store');
        $this->importer($this->createStub(Import::class))
            ->import($this->context(false), ['mode' => 'declared'], new NullOutput());
    }

    public function testValidatorRequiresAStoreSectionForDeclaredProducts(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops"']);
        $profile = new Profile(['code' => 'fixture', 'products' => ['mode' => 'declared']], $this->profileDir);

        self::assertContains(
            'Declared products need a store section: their categories must sit under the profile\'s own root.',
            (new ProfileValidator())->validate($profile)
        );
    }

    /**
     * @param string[] $rows sku,categories lines
     */
    private function writeCsv(array $rows): void
    {
        $this->writeFile($this->profileDir . '/products.csv', "sku,categories\n" . implode("\n", $rows) . "\n");
    }

    private function context(bool $withStore): RunContext
    {
        $profile = new Profile(['code' => 'fixture'], $this->profileDir);
        $context = new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));
        if ($withStore) {
            $context->setStore(new StoreContext(2, 3, 4, 5));
        }

        return $context;
    }

    private function importer(Import $import, ?\Throwable $deleteFailure = null): DeclaredProductImporter
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entriesOfType')->willReturn([]);
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key): void {
                $this->recorded[] = [$type, $id, $key];
            }
        );

        $table = '';
        $select = $this->createStub(Select::class);
        foreach (['where', 'order', 'distinct', 'join'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('from')->willReturnCallback(function (mixed $name) use (&$table, $select): Select {
            $table = $name;
            return $select;
        });
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchPairs')->willReturnOnConsecutiveCalls([], ['FX-1' => 11, 'FX-2' => 12]);
        $connection->method('fetchOne')->willReturnCallback(
            static function () use (&$table): string {
                return $table === 'importexport_importdata' ? '40' : '1/5';
            }
        );
        $connection->method('delete')->willReturnCallback(
            function (string $name, mixed $where) use ($deleteFailure): int {
                $this->deleted[] = [$name, $where];
                if ($deleteFailure !== null) {
                    throw $deleteFailure;
                }
                return 1;
            }
        );
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls([6], [6, 7], [self::LONG_IMAGE]);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $root = $this->createStub(CategoryInterface::class);
        $root->method('getName')->willReturn('Fixture Root');
        $categories = $this->createStub(CategoryRepositoryInterface::class);
        $categories->method('get')->willReturn($root);

        $importFactory = $this->createStub(ImportFactory::class);
        $importFactory->method('create')->willReturn($import);

        $csvFactory = $this->createStub(CsvFactory::class);
        $csvFactory->method('create')->willReturn($this->createStub(Csv::class));

        return new DeclaredProductImporter(
            $importFactory,
            $csvFactory,
            $this->createStub(ReadFactory::class),
            $resource,
            $tracker,
            $categories
        );
    }
}

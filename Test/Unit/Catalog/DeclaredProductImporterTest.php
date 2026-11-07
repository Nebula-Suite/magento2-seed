<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Catalog;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem\Directory\Read;
use Magento\Framework\Filesystem\Directory\ReadFactory;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\Source\Csv;
use Magento\ImportExport\Model\Import\Source\CsvFactory;
use Magento\ImportExport\Model\ImportFactory;
use Magento\InventoryApi\Api\Data\SourceInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Catalog\DeclaredProductImporter;
use Siteation\Seed\Model\Catalog\StockReseeder;
use Siteation\Seed\Model\Catalog\WebpImageConverter;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Profile\ProfileValidator;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\ContentHash;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Siteation\Seed\Test\Unit\TempDir;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

class DeclaredProductImporterTest extends TestCase
{
    use TempDir;

    private const LONG_IMAGE = '/f/x/fixture-product-with-a-very-long-descriptive-image-file-name-front.webp';

    /** @var array<int, array{string, string, string}> type, entity id, natural key */
    private array $recorded = [];

    /** @var array<int, array{string, mixed}> table, where */
    private array $deleted = [];

    private string $profileDir;
    private string $root;

    /** @var array<string, mixed> */
    private array $importData = [];

    /** @var array<string, mixed> */
    private array $csvSource = [];

    private string $sourceDir = '';

    private int $positionWrites = 0;

    /** @var array<string, string> "type|sku" => content hash the tracker holds */
    private array $hashes = [];

    /** @var array<string, string> "type|sku" => content hash saved during the run */
    private array $saved = [];

    private string $updatedAt = 't1';

    /** @var array<string, array<string, array{float, int}>> sku => source code => quantity, status */
    private array $sourceItems = [];

    private int $sourceItemWrites = 0;

    protected function setUp(): void
    {
        $this->recorded = [];
        $this->deleted = [];
        $this->profileDir = $this->tempDir();
        $this->root = $this->tempDir();
        $this->importData = [];
        $this->csvSource = [];
        $this->sourceDir = '';
        $this->positionWrites = 0;
        $this->hashes = [];
        $this->saved = [];
        $this->updatedAt = 't1';
        $this->sourceItems = [];
        $this->sourceItemWrites = 0;
    }

    public function testImportsConvertedWebpFromAWorkDirectoryAndRemovesItAfterwards(): void
    {
        $this->writeFile(
            $this->profileDir . '/products.csv',
            "sku,categories,base_image\nFX-1,\"Fixture Root/Tops\",/b/p/front.webp\n"
        );
        $image = imagecreatetruecolor(4, 4);
        mkdir($this->root . '/pub/media/import/seed/fixture/b/p', 0775, true);
        imagewebp($image, $this->root . '/pub/media/import/seed/fixture/b/p/front.webp');
        $import = $this->createStub(Import::class);
        $import->method('validateSource')->willReturnCallback(function (): bool {
            $work = $this->root . '/var/seed-import-run-1';
            self::assertSame(IMAGETYPE_JPEG, getimagesize($work . '/images/b/p/front.jpg')[2]);
            self::assertStringContainsString('/b/p/front.jpg', (string) file_get_contents($work . '/products.csv'));
            return true;
        });
        $import->method('importSource')->willReturn(true);
        $import->method('getErrorAggregator')->willReturn(
            $this->createStub(Import\ErrorProcessing\ProcessingErrorAggregatorInterface::class)
        );
        $import->method('setData')->willReturnCallback(function (array $data) use ($import): Import {
            $this->importData = $data;
            return $import;
        });

        $this->importer($import)->import(
            $this->context(true),
            ['mode' => 'declared', 'images_dir' => 'pub/media/import/seed/fixture'],
            new NullOutput()
        );

        self::assertSame('var/seed-import-run-1/images', $this->importData[Import::FIELD_NAME_IMG_FILE_DIR]);
        self::assertSame('products.csv', $this->csvSource['file']);
        self::assertDirectoryDoesNotExist($this->root . '/var/seed-import-run-1');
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

    public function testReseedImportsOnlyTheSkusThatDoNotExistYet(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops"', 'FX-2,"Fixture Root/Tops/Tees"', 'FX-2,']);
        $imported = '';
        $import = $this->createStub(Import::class);
        $import->method('validateSource')->willReturnCallback(function () use (&$imported): bool {
            $imported = (string) file_get_contents($this->sourceDir . '/' . $this->csvSource['file']);
            return true;
        });
        $import->method('importSource')->willReturn(true);
        $import->method('getErrorAggregator')->willReturn(
            $this->createStub(Import\ErrorProcessing\ProcessingErrorAggregatorInterface::class)
        );

        $this->importer($import, null, ['FX-1' => 11], ['FX-1'])
            ->import($this->context(true), ['mode' => 'declared'], new NullOutput());

        self::assertSame("sku,categories\nFX-2,\"Fixture Root/Tops/Tees\"\nFX-2,\n", $imported);
        self::assertNotContains([EntityTracker::TYPE_PRODUCT, '', 'FX-1'], $this->recorded);
    }

    public function testReseedLinksANewChildToAnExistingConfigurableWithoutRewritingTheParent(): void
    {
        $this->writeFile(
            $this->profileDir . '/products.csv',
            "sku,product_type,name,configurable_variations\n"
            . "FX-P,configurable,Parent,\"sku=FX-1,size=S|sku=FX-2,size=M\"\n"
            . "FX-P,,Parent nl,\n"
            . "FX-1,simple,Child one,\n"
            . "FX-2,simple,Child two,\n"
            . "FX-Q,configurable,Other,\"sku=FX-1,size=S\"\n"
        );
        $imported = '';
        $import = $this->createStub(Import::class);
        $import->method('validateSource')->willReturnCallback(function () use (&$imported): bool {
            $imported = (string) file_get_contents($this->sourceDir . '/' . $this->csvSource['file']);
            return true;
        });
        $import->method('importSource')->willReturn(true);
        $import->method('getErrorAggregator')->willReturn(
            $this->createStub(Import\ErrorProcessing\ProcessingErrorAggregatorInterface::class)
        );

        $this->importer($import, null, ['FX-P' => 10, 'FX-1' => 11, 'FX-Q' => 13], ['FX-P', 'FX-1', 'FX-Q'])
            ->import($this->context(true), ['mode' => 'declared'], new NullOutput());

        self::assertSame(
            "sku,product_type,name,configurable_variations\n"
            . "FX-P,configurable,,\"sku=FX-1,size=S|sku=FX-2,size=M\"\n"
            . "FX-2,simple,\"Child two\",\n",
            $imported
        );
    }

    public function testReseedWithEveryProductPresentImportsNothingAndKeepsPositions(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops"']);
        $import = $this->createMock(Import::class);
        $import->expects(self::never())->method('validateSource');
        $import->expects(self::never())->method('importSource');
        $output = new BufferedOutput();

        $this->importer($import, null, ['FX-1' => 11], ['FX-1'])->import(
            $this->context(true),
            ['mode' => 'declared', 'positions' => ['Fixture Root/Tops' => ['FX-1']]],
            $output
        );

        self::assertSame(0, $this->positionWrites);
        self::assertStringContainsString('1 declared products already exist', $output->fetch());
    }

    public function testReseedThatImportsNewSkusLeavesExistingPositionsAlone(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops"', 'FX-2,"Fixture Root/Tops"']);
        $import = $this->createStub(Import::class);
        $import->method('validateSource')->willReturn(true);
        $import->method('importSource')->willReturn(true);
        $import->method('getErrorAggregator')->willReturn(
            $this->createStub(Import\ErrorProcessing\ProcessingErrorAggregatorInterface::class)
        );

        $this->importer($import, null, ['FX-1' => 11], ['FX-1'])->import(
            $this->context(true),
            ['mode' => 'declared', 'positions' => ['Fixture Root/Tops' => ['FX-2', 'FX-1']]],
            new NullOutput()
        );

        self::assertSame(0, $this->positionWrites);
    }

    public function testRewritesDefaultCategoryToACodedViewRoot(): void
    {
        $this->rootName = 'Nebula Track';
        $this->writeCsv(['FX-1,"Default Category/Tops,Default Category/Sale/Shoes"', 'FX-2,Default Category']);

        $csv = $this->importProducts(1)[0];

        self::assertStringContainsString('"Nebula Track/Tops,Nebula Track/Sale/Shoes"', $csv);
        self::assertStringContainsString('FX-2,"Nebula Track"', $csv);
        self::assertStringNotContainsString('Default Category', $csv);
    }

    public function testLeavesDefaultCategoryOnACleanShop(): void
    {
        $this->rootName = 'Default Category';
        $this->writeCsv(['FX-1,"Default Category/Tops"']);

        $csv = $this->importProducts(1)[0];

        self::assertStringContainsString('Default Category/Tops', $csv);
    }

    public function testKeepsPathsThatAlreadyStartWithTheRoot(): void
    {
        $this->rootName = 'Nebula Track';
        $this->writeCsv(['FX-1,"Nebula Track/Tops,Default Category/Sale"']);

        $csv = $this->importProducts(1)[0];

        self::assertStringContainsString('"Nebula Track/Tops,Nebula Track/Sale"', $csv);
    }

    public function testRefusesCategoryPathsOutsideTheProfileRoot(): void
    {
        $this->writeCsv(['FX-1,"Fixture Root/Tops,Other Root/Sale"']);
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

    public function testFirstImportSavesTheHashesOfWhatItWrote(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);

        $this->importProducts(1);

        self::assertSame([
            'product|FX-1', 'product_row|FX-1', 'product_images|FX-1',
        ], array_keys($this->sortedSaved()));
        self::assertSame(
            ContentHash::of(['row' => $this->saved['product_row|FX-1'], 'updated_at' => 't1']),
            $this->saved['product|FX-1']
        );
    }

    public function testRerunWithTheSameFileReimportsNothing(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->importProducts(1);
        $this->hashes = $this->saved;

        self::assertSame([], $this->importProducts(0, ['FX-1' => 11], ['FX-1']));
    }

    public function testChangedRowOfAnUntouchedProductIsReimportedWithoutStockAndWithoutUnchangedImages(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->recorded = [];
        $this->writeProducts(['FX-1,"Fixture Root/Sale",9,/a.jpg']);

        $imports = $this->importProducts(1, ['FX-1' => 11], ['FX-1']);

        self::assertSame(["sku,categories,base_image\nFX-1,\"Fixture Root/Sale\",\n"], $imports);
        self::assertNotContains([EntityTracker::TYPE_PRODUCT, '', 'FX-1'], $this->recorded);
    }

    public function testChangedImagesStayInTheReimport(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/b.jpg']);

        $imports = $this->importProducts(1, ['FX-1' => 11], ['FX-1']);

        self::assertSame(["sku,categories,base_image\nFX-1,\"Fixture Root/Tops\",/b.jpg\n"], $imports);
    }

    public function testStockOnlyChangeReimportsNothing(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->writeProducts(['FX-1,"Fixture Root/Tops",99,/a.jpg']);

        self::assertSame([], $this->importProducts(0, ['FX-1' => 11], ['FX-1']));
    }

    public function testFirstImportSavesTheStockItReceived(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->sourceItems = ['FX-1' => ['default' => [5.0, 1]]];

        $this->importProducts(1);

        self::assertArrayHasKey('product_stock|FX-1', $this->saved);
        self::assertContains([EntityTracker::TYPE_PRODUCT_STOCK, '11', 'FX-1'], $this->recorded);
    }

    public function testStockOnlyChangeReachesAnExistingShopThroughItsSourceItem(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->sourceItems = ['FX-1' => ['default' => [5.0, 1]]];
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->saved = [];
        $this->writeProducts(['FX-1,"Fixture Root/Tops",99,/a.jpg']);

        self::assertSame([], $this->importProducts(0, ['FX-1' => 11], ['FX-1']));

        self::assertSame(['FX-1' => ['default' => [99.0, 1]]], $this->sourceItems);
        self::assertSame(1, $this->sourceItemWrites);
        self::assertNotSame($this->hashes['product_stock|FX-1'], $this->saved['product_stock|FX-1']);
    }

    public function testQuantityOnlyChangePutsAnOutOfStockSeedItemBackInStock(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",0,/a.jpg']);
        $this->sourceItems = ['FX-1' => ['default' => [0.0, 0]]];
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->saved = [];
        $this->writeProducts(['FX-1,"Fixture Root/Tops",99,/a.jpg']);

        $this->importProducts(0, ['FX-1' => 11], ['FX-1']);

        self::assertSame(['FX-1' => ['default' => [99.0, 1]]], $this->sourceItems);
    }

    public function testQuantityOnlyChangeToZeroTakesTheSeedItemOutOfStock(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->sourceItems = ['FX-1' => ['default' => [5.0, 1]]];
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->saved = [];
        $this->writeProducts(['FX-1,"Fixture Root/Tops",0,/a.jpg']);

        $this->importProducts(0, ['FX-1' => 11], ['FX-1']);

        self::assertSame(['FX-1' => ['default' => [0.0, 0]]], $this->sourceItems);
    }

    public function testUnknownSourceCodeIsSkippedWithAWarningBeforeAnythingIsWritten(): void
    {
        $this->writeFile(
            $this->profileDir . '/products.csv',
            "sku,categories,qty,base_image,source_code\n"
            . "FX-1,\"Fixture Root/Tops\",5,/a.jpg,default\n"
            . "FX-1,\"Fixture Root/Tops\",3,/a.jpg,warehouse_x\n"
        );
        $this->sourceItems = ['FX-1' => ['default' => [5.0, 1]]];
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->saved = [];
        $this->writeFile(
            $this->profileDir . '/products.csv',
            "sku,categories,qty,base_image,source_code\n"
            . "FX-1,\"Fixture Root/Tops\",99,/a.jpg,default\n"
            . "FX-1,\"Fixture Root/Tops\",3,/a.jpg,warehouse_x\n"
        );
        $output = new BufferedOutput();

        $this->importProducts(0, ['FX-1' => 11], ['FX-1'], $output);

        self::assertSame(['FX-1' => ['default' => [99.0, 1]]], $this->sourceItems);
        self::assertStringContainsString('warehouse_x', $output->fetch());
    }

    public function testMerchantStockEditSurvivesAReseed(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->sourceItems = ['FX-1' => ['default' => [5.0, 1]]];
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->sourceItems = ['FX-1' => ['default' => [7.0, 1]]];
        $this->writeProducts(['FX-1,"Fixture Root/Tops",99,/a.jpg']);

        $this->importProducts(0, ['FX-1' => 11], ['FX-1']);

        self::assertSame(['FX-1' => ['default' => [7.0, 1]]], $this->sourceItems);
        self::assertSame(0, $this->sourceItemWrites);
    }

    public function testSeededSkuWithoutSourceItemsGetsTheDeclaredOnesBack(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->sourceItems = ['FX-1' => ['default' => [5.0, 1]]];
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->saved = [];
        $this->sourceItems = [];

        $this->importProducts(0, ['FX-1' => 11], ['FX-1']);

        self::assertSame(['FX-1' => ['default' => [5.0, 1]]], $this->sourceItems);
        self::assertSame(1, $this->sourceItemWrites);
        self::assertArrayHasKey('product_stock|FX-1', $this->saved);
    }

    public function testUnchangedFileLeavesStockAndHashesAlone(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->sourceItems = ['FX-1' => ['default' => [5.0, 1]]];
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->saved = [];

        $this->importProducts(0, ['FX-1' => 11], ['FX-1']);

        self::assertSame(0, $this->sourceItemWrites);
        self::assertSame([], $this->saved);
    }

    public function testStockOfAShopSeededBeforeStockHashesWereKeptIsLeftAlone(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",99,/a.jpg']);
        $this->sourceItems = ['FX-1' => ['default' => [5.0, 1]]];

        $this->importProducts(0, ['FX-1' => 11], ['FX-1']);

        self::assertSame(['FX-1' => ['default' => [5.0, 1]]], $this->sourceItems);
        self::assertSame(0, $this->sourceItemWrites);
        self::assertSame([], $this->saved);
    }

    public function testStockAlreadyMatchingTheCsvIsAdoptedWithoutAWrite(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->sourceItems = ['FX-1' => ['default' => [5.0, 1]]];

        $this->importProducts(0, ['FX-1' => 11], ['FX-1']);

        self::assertSame(0, $this->sourceItemWrites);
        self::assertArrayHasKey('product_stock|FX-1', $this->saved);
    }

    public function testProductSavedByAMerchantSinceTheSeedIsLeftAlone(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->updatedAt = 't2';
        $this->writeProducts(['FX-1,"Fixture Root/Sale",5,/a.jpg']);

        self::assertSame([], $this->importProducts(0, ['FX-1' => 11], ['FX-1']));
    }

    public function testProductSeededBeforeHashesWereKeptIsLeftAlone(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Sale",5,/a.jpg']);

        self::assertSame([], $this->importProducts(0, ['FX-1' => 11], ['FX-1']));
    }

    public function testNewAndChangedProductsRunAsTwoPassesAndOnlyTheReimportLosesItsStock(): void
    {
        $this->writeProducts(['FX-1,"Fixture Root/Tops",5,/a.jpg']);
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->writeProducts(['FX-1,"Fixture Root/Sale",9,/a.jpg', 'FX-2,"Fixture Root/Tops",3,/c.jpg']);

        $imports = $this->importProducts(2, ['FX-1' => 11], ['FX-1']);

        self::assertSame([
            "sku,categories,qty,base_image\nFX-2,\"Fixture Root/Tops\",3,/c.jpg\n",
            "sku,categories,base_image\nFX-1,\"Fixture Root/Sale\",\n",
        ], $imports);
    }

    public function testReimportedConfigurableKeepsItsFullRowInsteadOfALinkOnlyRow(): void
    {
        $csv = static fn (string $name, string $variations, string $extra): string => "sku,product_type,name,configurable_variations\n"
            . "FX-1,configurable,$name,\"$variations\"\n"
            . "FX-2,simple,Two,\n" . $extra;
        $this->writeFile($this->profileDir . '/products.csv', $csv('Parent', 'sku=FX-2,size=S', ''));
        $this->importProducts(1);
        $this->hashes = $this->saved;
        $this->writeFile(
            $this->profileDir . '/products.csv',
            $csv('Parent renamed', 'sku=FX-2,size=S|sku=FX-3,size=M', "FX-3,simple,Three,\n")
        );

        $imports = $this->importProducts(2, ['FX-1' => 11, 'FX-2' => 12], ['FX-1', 'FX-2']);

        self::assertSame("sku,product_type,name,configurable_variations\nFX-3,simple,Three,\n", $imports[0]);
        self::assertSame(
            "sku,product_type,name,configurable_variations\nFX-1,configurable,\"Parent renamed\",\"sku=FX-2,size=S|sku=FX-3,size=M\"\n",
            $imports[1]
        );
    }

    /**
     * @param string[] $rows sku,categories,qty,base_image lines
     */
    private function writeProducts(array $rows): void
    {
        $this->writeFile(
            $this->profileDir . '/products.csv',
            "sku,categories,qty,base_image\n" . implode("\n", $rows) . "\n"
        );
    }

    /**
     * @param int $passes how many import passes the run must make
     * @param array<string, int> $existing
     * @param string[] $tracked
     * @param OutputInterface|null $output
     * @return string[] the CSV each pass imported
     */
    private function importProducts(int $passes, array $existing = [], array $tracked = [], ?OutputInterface $output = null): array
    {
        $imports = [];
        $import = $this->createStub(Import::class);
        $import->method('validateSource')->willReturnCallback(function () use (&$imports): bool {
            $imports[] = (string) file_get_contents($this->sourceDir . '/' . $this->csvSource['file']);
            return true;
        });
        $import->method('importSource')->willReturn(true);
        $import->method('getErrorAggregator')->willReturn(
            $this->createStub(Import\ErrorProcessing\ProcessingErrorAggregatorInterface::class)
        );

        $this->importer($import, null, $existing, $tracked)
            ->import($this->context(true), ['mode' => 'declared'], $output ?? new NullOutput());
        self::assertCount($passes, $imports);

        return $imports;
    }

    /**
     * @return array<string, string>
     */
    private function sortedSaved(): array
    {
        $saved = $this->saved;
        ksort($saved);
        uksort($saved, static fn (string $a, string $b): int => strlen($a) <=> strlen($b));

        return $saved;
    }

    /**
     * @param string[] $rows sku,categories lines
     */
    private string $rootName = 'Fixture Root';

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

    /**
     * @param Import $import
     * @param \Throwable|null $deleteFailure
     * @param array<string, int> $existing sku => id of the products already in the catalog
     * @param string[] $tracked SKUs the profile already tracks
     * @return DeclaredProductImporter
     */
    private function importer(
        Import $import,
        ?\Throwable $deleteFailure = null,
        array $existing = [],
        array $tracked = []
    ): DeclaredProductImporter {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entriesOfType')->willReturn(
            array_map(static fn (string $sku): array => ['natural_key' => $sku], $tracked)
        );
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key): void {
                $this->recorded[] = [$type, $id, $key];
            }
        );

        $tracker->method('contentHash')->willReturnCallback(
            fn (string $profile, string $type, string $key): ?string => $this->hashes[$type . '|' . $key] ?? null
        );
        $tracker->method('saveContentHash')->willReturnCallback(
            function (string $profile, string $type, string $key, string $hash): void {
                $this->saved[$type . '|' . $key] = $hash;
            }
        );

        $table = '';
        $columns = null;
        $select = $this->createStub(Select::class);
        foreach (['where', 'order', 'distinct', 'join'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('from')->willReturnCallback(function (mixed $name, mixed $cols = null) use (&$table, &$columns, $select): Select {
            $table = $name;
            $columns = $cols;
            return $select;
        });
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $pairs = [$existing, ['FX-1' => 11, 'FX-2' => 12]];
        $connection->method('fetchPairs')->willReturnCallback(
            function () use (&$pairs, &$columns): array {
                if (is_array($columns) && in_array('updated_at', $columns, true)) {
                    return array_fill_keys(array_keys($pairs[0]), $this->updatedAt);
                }
                return count($pairs) > 1 ? array_shift($pairs) : $pairs[0];
            }
        );
        $connection->method('insertOnDuplicate')->willReturnCallback(function (): int {
            $this->positionWrites++;
            return 1;
        });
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
        $root->method('getName')->willReturn($this->rootName);
        $categories = $this->createStub(CategoryRepositoryInterface::class);
        $categories->method('get')->willReturn($root);

        $importFactory = $this->createStub(ImportFactory::class);
        $importFactory->method('create')->willReturn($import);

        $csvFactory = $this->createStub(CsvFactory::class);
        $csvFactory->method('create')->willReturnCallback(function (array $args): Csv {
            $this->csvSource = $args;
            return $this->createStub(Csv::class);
        });

        $directoryList = $this->createStub(DirectoryList::class);
        $directoryList->method('getRoot')->willReturn($this->root);
        $directoryList->method('getPath')->willReturn($this->root . '/var');

        $readFactory = $this->createStub(ReadFactory::class);
        $readFactory->method('create')->willReturnCallback(function (string $dir): Read {
            $this->sourceDir = $dir;
            return $this->createStub(Read::class);
        });

        $sourceItems = $this->createStub(GetSourceItemsBySkuInterface::class);
        $sourceItems->method('execute')->willReturnCallback(function (string $sku): array {
            $items = [];
            foreach ($this->sourceItems[$sku] ?? [] as $source => [$quantity, $status]) {
                $item = new FakeSourceItem();
                $item->setSku($sku);
                $item->setSourceCode($source);
                $item->setQuantity($quantity);
                $item->setStatus($status);
                $items[] = $item;
            }
            return $items;
        });
        $itemFactory = $this->createStub(SourceItemInterfaceFactory::class);
        $itemFactory->method('create')->willReturnCallback(static fn (): FakeSourceItem => new FakeSourceItem());
        $sourceRepository = $this->createStub(SourceRepositoryInterface::class);
        $sourceRepository->method('get')->willReturnCallback(function (string $code): SourceInterface {
            if ($code !== 'default') {
                throw new NoSuchEntityException(__('No such source.'));
            }
            return $this->createStub(SourceInterface::class);
        });
        $itemsSave = $this->createStub(SourceItemsSaveInterface::class);
        $itemsSave->method('execute')->willReturnCallback(function (array $items): void {
            $this->sourceItemWrites++;
            foreach ($items as $item) {
                $this->sourceItems[$item->getSku()][$item->getSourceCode()] = [$item->getQuantity(), $item->getStatus()];
            }
        });

        return new DeclaredProductImporter(
            $importFactory,
            $csvFactory,
            $readFactory,
            $resource,
            $tracker,
            $categories,
            new WebpImageConverter(),
            $directoryList,
            new StockReseeder($sourceItems, $itemFactory, $itemsSave, $sourceRepository, $tracker)
        );
    }
}

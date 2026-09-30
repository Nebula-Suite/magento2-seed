<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Profile;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Filesystem\Driver\File as FileDriver;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Profile\ProfileLoader;
use Siteation\Seed\Test\Unit\TempDir;

class ProfileLoaderTest extends TestCase
{
    use TempDir;

    private string $seedModule;
    private string $demoModule;

    protected function setUp(): void
    {
        $this->seedModule = $this->tempDir();
        $this->demoModule = $this->tempDir();
        $this->writeFile($this->seedModule . '/profiles/wine/profile.json', '{"label": "Wine"}');
        $this->writeFile($this->demoModule . '/seed/beauty/profile.json', '{"label": "Beauty"}');
        $this->writeFile($this->demoModule . '/seed/beauty/products.json', '{"mode": "declared"}');
        $this->writeFile($this->demoModule . '/seed/beauty/media.json', '{"url": "media.tar.gz"}');
    }

    public function testLoadsProfileRegisteredByAnotherModule(): void
    {
        $profile = $this->loader(['beauty' => 'Nebula_DemoDataBeauty::seed/beauty'])->load('beauty');

        self::assertSame('beauty', $profile->getCode());
        self::assertSame('Beauty', $profile->getLabel());
        self::assertSame(['mode' => 'declared'], $profile->getProducts());
        self::assertSame(['url' => 'media.tar.gz'], $profile->get('media'));
        self::assertSame($this->demoModule . '/seed/beauty', $profile->getDirectory());
    }

    public function testBundledProfilesStillLoad(): void
    {
        $profile = $this->loader(['beauty' => 'Nebula_DemoDataBeauty::seed/beauty'])->load('wine');

        self::assertSame($this->seedModule . '/profiles/wine', $profile->getDirectory());
    }

    public function testListsBundledAndRegisteredCodes(): void
    {
        self::assertSame(
            ['beauty', 'wine'],
            $this->loader(['beauty' => 'Nebula_DemoDataBeauty::seed/beauty'])->listCodes()
        );
    }

    public function testRefusesCodeThatIsBothBundledAndRegistered(): void
    {
        $this->expectExceptionMessage('both bundled');
        $this->loader(['wine' => 'Nebula_DemoDataBeauty::seed/beauty'])->load('wine');
    }

    public function testRefusesMalformedSource(): void
    {
        $this->expectExceptionMessage('Module_Name::relative/dir');
        $this->loader(['beauty' => 'seed/beauty'])->load('beauty');
    }

    public function testRefusesSourceOfMissingModule(): void
    {
        $this->expectExceptionMessage('not installed');
        $this->loader(['beauty' => 'Nebula_Absent::seed/beauty'])->load('beauty');
    }

    /** @param array<string, string> $sources */
    private function loader(array $sources): ProfileLoader
    {
        $registrar = $this->createStub(ComponentRegistrar::class);
        $registrar->method('getPath')->willReturnMap([
            [ComponentRegistrar::MODULE, 'Siteation_Seed', $this->seedModule],
            [ComponentRegistrar::MODULE, 'Nebula_DemoDataBeauty', $this->demoModule],
            [ComponentRegistrar::MODULE, 'Nebula_Absent', null],
        ]);

        return new ProfileLoader($registrar, new FileDriver(), new Json(), $sources);
    }
}

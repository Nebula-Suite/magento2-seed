<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Api\Data\RegionInterface;
use Magento\Customer\Api\Data\RegionInterfaceFactory;
use Magento\Directory\Model\Region;
use Magento\Directory\Model\RegionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Customer\AddressPool;
use Siteation\Seed\Model\Generator\CustomerGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\BufferedOutput;

class CustomerGeneratorTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $addresses = [];

    /** @var array<int, array{string, string}> */
    private array $regionLookups = [];

    public function testUsesTheStoreDefaultCountryAndResolvesTheStateRegion(): void
    {
        $this->generator('US')->generate($this->context(['count' => 3]), new BufferedOutput());

        self::assertCount(3, $this->addresses);
        foreach ($this->addresses as $address) {
            self::assertSame('US', $address['setCountryId']);
            self::assertSame(12, $address['setRegionId']);
            self::assertMatchesRegularExpression('/^\d{5}$/', $address['setPostcode']);
        }
        self::assertSame('US', $this->regionLookups[0][1]);
    }

    public function testProfileCountryWinsOverTheStoreDefault(): void
    {
        $this->generator('US')->generate($this->context(['count' => 2, 'country' => 'nl']), new BufferedOutput());

        foreach ($this->addresses as $address) {
            self::assertSame('NL', $address['setCountryId']);
            self::assertArrayNotHasKey('setRegionId', $address);
        }
        self::assertSame([], $this->regionLookups);
    }

    public function testUnsupportedCountryFallsBackToTheDefaultPools(): void
    {
        $output = new BufferedOutput();
        $this->generator('DE')->generate($this->context(['count' => 1]), $output);

        self::assertSame(AddressPool::DEFAULT_COUNTRY, $this->addresses[0]['setCountryId']);
        self::assertStringContainsString('No address pool for country "DE"', $output->fetch());
    }

    private function generator(string $storeCountry): CustomerGenerator
    {
        $customerFactory = $this->createStub(CustomerInterfaceFactory::class);
        $customerFactory->method('create')->willReturnCallback(function () {
            $customer = $this->createStub(CustomerInterface::class);
            foreach (['setWebsiteId', 'setStoreId', 'setGroupId', 'setEmail', 'setFirstname', 'setLastname', 'setAddresses'] as $method) {
                $customer->method($method)->willReturnSelf();
            }

            return $customer;
        });

        $addressFactory = $this->createStub(AddressInterfaceFactory::class);
        $addressFactory->method('create')->willReturnCallback(fn () => $this->recordingAddress());

        $regionDataFactory = $this->createStub(RegionInterfaceFactory::class);
        $regionDataFactory->method('create')->willReturnCallback(function () {
            $region = $this->createStub(RegionInterface::class);
            foreach (['setRegionId', 'setRegionCode', 'setRegion'] as $method) {
                $region->method($method)->willReturnSelf();
            }

            return $region;
        });

        $directoryRegionFactory = $this->createStub(RegionFactory::class);
        $directoryRegionFactory->method('create')->willReturnCallback(function () {
            $loaded = false;
            $region = $this->createStub(Region::class);
            $region->method('loadByCode')->willReturnCallback(
                function (string $code, string $country) use (&$loaded, $region) {
                    $this->regionLookups[] = [$code, $country];
                    $loaded = true;

                    return $region;
                }
            );
            $region->method('getId')->willReturnCallback(static function () use (&$loaded): ?int {
                return $loaded ? 12 : null;
            });
            $region->method('getData')->willReturnCallback(static fn ($key = '') => $key === 'code' ? 'OR' : null);
            $region->method('getName')->willReturn('Oregon');

            return $region;
        });

        $saved = $this->createStub(CustomerInterface::class);
        $saved->method('getId')->willReturn(7);
        $repository = $this->createStub(CustomerRepositoryInterface::class);
        $repository->method('save')->willReturn($saved);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path, string $scope, int $storeId): ?string =>
                $path === 'general/country/default' && $scope === ScopeInterface::SCOPE_STORE && $storeId === 3
                    ? $storeCountry
                    : null
        );

        return new CustomerGenerator(
            $customerFactory,
            $addressFactory,
            $regionDataFactory,
            $repository,
            $this->createStub(EncryptorInterface::class),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(EntityTracker::class),
            $scopeConfig,
            $directoryRegionFactory,
            new AddressPool()
        );
    }

    private function recordingAddress(): AddressInterface
    {
        $index = count($this->addresses);
        $this->addresses[$index] = [];
        $address = $this->createStub(AddressInterface::class);
        $setters = ['setFirstname', 'setLastname', 'setStreet', 'setCity', 'setPostcode', 'setCountryId',
            'setTelephone', 'setIsDefaultBilling', 'setIsDefaultShipping', 'setRegionId', 'setRegion'];
        foreach ($setters as $method) {
            $address->method($method)->willReturnCallback(function ($value) use ($index, $method, $address) {
                $this->addresses[$index][$method] = $value;

                return $address;
            });
        }

        return $address;
    }

    /** @param array<string, mixed> $customers */
    private function context(array $customers): RunContext
    {
        $context = new RunContext(
            'run-1',
            1,
            new Profile(['code' => 'track', 'customers' => $customers], '/srv/seed/track'),
            '2026-01-01',
            new SeededRandom(1)
        );
        $context->setStore(new StoreContext(1, 1, 3, 2));

        return $context;
    }
}

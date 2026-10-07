<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Customer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Customer\AddressPool;
use Siteation\Seed\Model\Random\SeededRandom;

class AddressPoolTest extends TestCase
{
    public function testDutchDrawsMatchTheEarlierHardcodedAddresses(): void
    {
        $pool = new AddressPool();
        $random = new SeededRandom(7);
        $legacy = new SeededRandom(7);

        for ($i = 0; $i < 25; $i++) {
            $name = $pool->name('NL', $random);
            $address = $pool->address('NL', $random);

            self::assertSame($this->legacyDraw($legacy), [
                $name['firstname'],
                $name['lastname'],
                $address['street'],
                $address['city'],
                $address['postcode'],
                $address['telephone'],
            ]);
            self::assertNull($address['region_code']);
        }
    }

    public function testUsAddressesCarryAStateZipAndFictionalPhone(): void
    {
        $pool = new AddressPool();
        $random = new SeededRandom(43);

        for ($i = 0; $i < 50; $i++) {
            $address = $pool->address('US', $random);

            self::assertMatchesRegularExpression('/^\d+ [A-Z][a-z]+ (Street|Avenue|Lane|Drive|Road)$/', $address['street']);
            self::assertMatchesRegularExpression('/^\d{5}$/', $address['postcode']);
            self::assertMatchesRegularExpression('/^\(\d{3}\) 555-01\d{2}$/', $address['telephone']);
            self::assertMatchesRegularExpression('/^[A-Z]{2}$/', (string) $address['region_code']);
        }
    }

    public function testIrishAddressesCarryAnEircodeAndCounty(): void
    {
        $pool = new AddressPool();
        $random = new SeededRandom(41);

        for ($i = 0; $i < 50; $i++) {
            $address = $pool->address('IE', $random);

            self::assertMatchesRegularExpression('/^[A-Z]\d{2} [ACDEFHKNPRTVWXY0-9]{4}$/', $address['postcode']);
            self::assertMatchesRegularExpression('/^08\d \d{3} \d{4}$/', $address['telephone']);
            self::assertStringStartsWith('County ', (string) $address['region']);
            self::assertNull($address['region_code']);
        }
    }

    #[DataProvider('countries')]
    public function testSameSeedGivesTheSameCustomer(string $country): void
    {
        $pool = new AddressPool();
        $first = new SeededRandom(99);
        $second = new SeededRandom(99);

        self::assertSame(
            [$pool->name($country, $first), $pool->address($country, $first)],
            [$pool->name($country, $second), $pool->address($country, $second)]
        );
    }

    /** @return array<string, array{string}> */
    public static function countries(): array
    {
        return ['NL' => ['NL'], 'US' => ['US'], 'IE' => ['IE']];
    }

    public function testNamesComeFromTheCountryPool(): void
    {
        $pool = new AddressPool();

        $us = $pool->name('US', new SeededRandom(1));
        $nl = $pool->name('NL', new SeededRandom(1));

        self::assertNotSame($us, $nl);
    }

    public function testUnsupportedCountryUsesTheDefaultPools(): void
    {
        $pool = new AddressPool();

        self::assertFalse($pool->supports('DE'));
        self::assertSame(['NL', 'US', 'IE'], $pool->countries());
        self::assertSame(
            $pool->address(AddressPool::DEFAULT_COUNTRY, new SeededRandom(5)),
            $pool->address('DE', new SeededRandom(5))
        );
    }

    /**
     * The draw sequence CustomerGenerator used while it only made Dutch addresses.
     *
     * @return string[]
     */
    private function legacyDraw(SeededRandom $random): array
    {
        $first = $random->pick(['Emma', 'Liam', 'Olivia', 'Noah', 'Ava', 'Lucas', 'Sophie', 'Daan', 'Mila', 'Finn',
            'Julia', 'Sem', 'Nora', 'Luca', 'Saar', 'Bram', 'Lina', 'Tess', 'Adam', 'Eva']);
        $last = $random->pick(['Jansen', 'DeVries', 'Bakker', 'Visser', 'Smit', 'Meijer', 'Mulder', 'Bos', 'Vos',
            'Peters', 'Hendriks', 'Dijkstra', 'Brouwer', 'King', 'Carter', 'Reed']);
        $street = $random->pick(['Kerkstraat', 'Dorpsstraat', 'Hoofdweg', 'Molenpad', 'Stationsweg', 'Lindenlaan',
            'Parkweg']) . ' ' . $random->range(1, 240);
        $city = $random->pick(['Amsterdam', 'Rotterdam', 'Utrecht', 'Eindhoven', 'Haarlem', 'Delft', 'Leiden',
            'Groningen']);
        $postcode = sprintf('%04d %s%s', $random->range(1000, 9999), chr($random->range(65, 90)), chr($random->range(65, 90)));
        $phone = sprintf('06%08d', $random->range(10000000, 99999999));

        return [$first, $last, $street, $city, $postcode, $phone];
    }
}

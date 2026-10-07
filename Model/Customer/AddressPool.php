<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Customer;

use Siteation\Seed\Model\Random\SeededRandom;

/**
 * Plausible names and postal addresses per country for seeded customers, drawn from a SeededRandom.
 *
 * NL keeps the draws (and so the output) the customer phase had before countries were configurable.
 * Phone numbers stay in ranges reserved for fiction or unassigned (US 555-01xx).
 */
class AddressPool
{
    public const DEFAULT_COUNTRY = 'NL';

    private const NAMES = [
        'NL' => [
            'first' => ['Emma', 'Liam', 'Olivia', 'Noah', 'Ava', 'Lucas', 'Sophie', 'Daan', 'Mila', 'Finn',
                'Julia', 'Sem', 'Nora', 'Luca', 'Saar', 'Bram', 'Lina', 'Tess', 'Adam', 'Eva'],
            'last' => ['Jansen', 'DeVries', 'Bakker', 'Visser', 'Smit', 'Meijer', 'Mulder', 'Bos', 'Vos',
                'Peters', 'Hendriks', 'Dijkstra', 'Brouwer', 'King', 'Carter', 'Reed'],
        ],
        'US' => [
            'first' => ['Emily', 'Jacob', 'Madison', 'Ethan', 'Hannah', 'Tyler', 'Olivia', 'Mason', 'Abigail',
                'Logan', 'Chloe', 'Ryan', 'Grace', 'Caleb', 'Zoe', 'Nathan', 'Avery', 'Hunter', 'Lily', 'Owen'],
            'last' => ['Johnson', 'Miller', 'Davis', 'Garcia', 'Wilson', 'Anderson', 'Taylor', 'Thomas', 'Moore',
                'Martin', 'Thompson', 'White', 'Harris', 'Clark', 'Lewis', 'Walker', 'Young', 'Hall'],
        ],
        'IE' => [
            'first' => ['Aoife', 'Cian', 'Niamh', 'Oisin', 'Saoirse', 'Darragh', 'Ciara', 'Conor', 'Siobhan',
                'Eoin', 'Roisin', 'Fionn', 'Clodagh', 'Ruairi', 'Orla', 'Sean', 'Caoimhe', 'Padraig', 'Grainne', 'Liam'],
            'last' => ['Murphy', 'Kelly', 'Walsh', 'Byrne', 'Ryan', 'Doyle', 'Brennan', 'Gallagher', 'Kennedy',
                'Lynch', 'Quinn', 'Fitzgerald', 'Nolan', 'Duffy', 'Daly', 'Cullen'],
        ],
    ];

    private const NL_CITIES = ['Amsterdam', 'Rotterdam', 'Utrecht', 'Eindhoven', 'Haarlem', 'Delft', 'Leiden',
        'Groningen'];
    private const NL_STREETS = ['Kerkstraat', 'Dorpsstraat', 'Hoofdweg', 'Molenpad', 'Stationsweg', 'Lindenlaan',
        'Parkweg'];

    /** @var array<int, array{city:string, region:string, zip:string, area:string}> */
    private const US_CITIES = [
        ['city' => 'Portland', 'region' => 'OR', 'zip' => '972', 'area' => '503'],
        ['city' => 'Denver', 'region' => 'CO', 'zip' => '802', 'area' => '303'],
        ['city' => 'Boulder', 'region' => 'CO', 'zip' => '803', 'area' => '720'],
        ['city' => 'Austin', 'region' => 'TX', 'zip' => '787', 'area' => '512'],
        ['city' => 'Seattle', 'region' => 'WA', 'zip' => '981', 'area' => '206'],
        ['city' => 'Minneapolis', 'region' => 'MN', 'zip' => '554', 'area' => '612'],
        ['city' => 'Burlington', 'region' => 'VT', 'zip' => '054', 'area' => '802'],
        ['city' => 'Asheville', 'region' => 'NC', 'zip' => '288', 'area' => '828'],
        ['city' => 'Salt Lake City', 'region' => 'UT', 'zip' => '841', 'area' => '801'],
        ['city' => 'Chicago', 'region' => 'IL', 'zip' => '606', 'area' => '312'],
        ['city' => 'Brooklyn', 'region' => 'NY', 'zip' => '112', 'area' => '718'],
        ['city' => 'San Diego', 'region' => 'CA', 'zip' => '921', 'area' => '619'],
    ];
    private const US_STREETS = ['Main Street', 'Oak Street', 'Maple Avenue', 'Cedar Lane', 'Pine Street',
        'Park Avenue', 'Lake Drive', 'Hillside Road', 'Elm Street', 'Washington Avenue'];

    /** @var array<int, array{city:string, county:string, routing:string}> */
    private const IE_CITIES = [
        ['city' => 'Dublin', 'county' => 'Dublin', 'routing' => 'D02'],
        ['city' => 'Dublin', 'county' => 'Dublin', 'routing' => 'D04'],
        ['city' => 'Dublin', 'county' => 'Dublin', 'routing' => 'D06'],
        ['city' => 'Cork', 'county' => 'Cork', 'routing' => 'T12'],
        ['city' => 'Galway', 'county' => 'Galway', 'routing' => 'H91'],
        ['city' => 'Limerick', 'county' => 'Limerick', 'routing' => 'V94'],
        ['city' => 'Waterford', 'county' => 'Waterford', 'routing' => 'X91'],
        ['city' => 'Kilkenny', 'county' => 'Kilkenny', 'routing' => 'R95'],
        ['city' => 'Sligo', 'county' => 'Sligo', 'routing' => 'F91'],
    ];
    private const IE_STREETS = ['Main Street', 'Church Road', 'Abbey Street', 'Strand Road', 'Mill Lane',
        'Green Street', 'Castle Road', 'Bridge Street'];
    private const EIRCODE_CHARS = 'ACDEFHKNPRTVWXY0123456789';

    /** @return string[] ISO country codes with their own pools */
    public function countries(): array
    {
        return array_keys(self::NAMES);
    }

    public function supports(string $country): bool
    {
        return isset(self::NAMES[$country]);
    }

    /**
     * Draws a first and last name for the country.
     *
     * @param string $country ISO code; an unsupported one uses the default pools
     * @param SeededRandom $random
     * @return array{firstname:string, lastname:string}
     */
    public function name(string $country, SeededRandom $random): array
    {
        $pool = self::NAMES[$country] ?? self::NAMES[self::DEFAULT_COUNTRY];

        return ['firstname' => $random->pick($pool['first']), 'lastname' => $random->pick($pool['last'])];
    }

    /**
     * Draws a postal address for the country. region_code is set where Magento needs a region id.
     *
     * @param string $country ISO code; an unsupported one uses the default pools
     * @param SeededRandom $random
     * @return array{street:string, city:string, postcode:string, telephone:string, region:?string, region_code:?string}
     */
    public function address(string $country, SeededRandom $random): array
    {
        return match ($country) {
            'US' => $this->us($random),
            'IE' => $this->ie($random),
            default => $this->nl($random),
        };
    }

    /** @return array{street:string, city:string, postcode:string, telephone:string, region:?string, region_code:?string} */
    private function nl(SeededRandom $random): array
    {
        return [
            'street' => $random->pick(self::NL_STREETS) . ' ' . $random->range(1, 240),
            'city' => $random->pick(self::NL_CITIES),
            'postcode' => sprintf('%04d %s%s', $random->range(1000, 9999), $this->letter($random), $this->letter($random)),
            'telephone' => sprintf('06%08d', $random->range(10000000, 99999999)),
            'region' => null,
            'region_code' => null,
        ];
    }

    /** @return array{street:string, city:string, postcode:string, telephone:string, region:?string, region_code:?string} */
    private function us(SeededRandom $random): array
    {
        $street = $random->range(12, 9800) . ' ' . $random->pick(self::US_STREETS);
        $city = $random->pick(self::US_CITIES);

        return [
            'street' => $street,
            'city' => $city['city'],
            'postcode' => $city['zip'] . sprintf('%02d', $random->range(1, 99)),
            'telephone' => sprintf('(%s) 555-01%02d', $city['area'], $random->range(0, 99)),
            'region' => null,
            'region_code' => $city['region'],
        ];
    }

    /** @return array{street:string, city:string, postcode:string, telephone:string, region:?string, region_code:?string} */
    private function ie(SeededRandom $random): array
    {
        $street = $random->range(1, 160) . ' ' . $random->pick(self::IE_STREETS);
        $city = $random->pick(self::IE_CITIES);
        $unique = '';
        for ($i = 0; $i < 4; $i++) {
            $unique .= self::EIRCODE_CHARS[$random->range(0, strlen(self::EIRCODE_CHARS) - 1)];
        }

        return [
            'street' => $street,
            'city' => $city['city'],
            'postcode' => $city['routing'] . ' ' . $unique,
            'telephone' => sprintf('08%d %03d %04d', $random->pick([3, 5, 6, 7]), $random->range(100, 999), $random->range(0, 9999)),
            'region' => 'County ' . $city['county'],
            'region_code' => null,
        ];
    }

    private function letter(SeededRandom $random): string
    {
        return chr($random->range(65, 90));
    }
}

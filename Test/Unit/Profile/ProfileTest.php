<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Profile;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Profile\Profile;

class ProfileTest extends TestCase
{
    public function testResolvesFileInsideProfileDirectory(): void
    {
        $profile = new Profile(['code' => 'beauty'], '/srv/seed/beauty');

        self::assertSame('/srv/seed/beauty/data/products.csv', $profile->resolveFile('data/products.csv'));
    }

    #[DataProvider('escapingPaths')]
    public function testRefusesPathOutsideProfileDirectory(string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Profile(['code' => 'beauty'], '/srv/seed/beauty'))->resolveFile($path);
    }

    /** @return array<string, array{string}> */
    public static function escapingPaths(): array
    {
        return [
            'parent' => ['../other/products.csv'],
            'nested parent' => ['data/../../products.csv'],
            'absolute' => ['/etc/passwd'],
            'empty' => [''],
        ];
    }

    public function testRefusesFilesWithoutDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Profile(['code' => 'beauty']))->resolveFile('products.csv');
    }

    public function testAttributeSetsReadsTheList(): void
    {
        $sets = [['name' => 'Skincare'], ['name' => 'Fragrance']];

        self::assertSame($sets, (new Profile(['attributes' => ['sets' => $sets]]))->getAttributeSets());
    }

    public function testAttributeSetsWrapsTheSingleSet(): void
    {
        $profile = new Profile(['attributes' => ['set' => ['name' => 'Siteation Furniture']]]);

        self::assertSame([['name' => 'Siteation Furniture']], $profile->getAttributeSets());
    }

    public function testAttributeSetsIsEmptyWithoutEither(): void
    {
        self::assertSame([], (new Profile(['attributes' => ['definitions' => []]]))->getAttributeSets());
    }
}

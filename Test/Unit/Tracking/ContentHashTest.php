<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Tracking;

use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Tracking\ContentHash;

class ContentHashTest extends TestCase
{
    public function testHashIgnoresFieldOrderAndNullEqualsEmpty(): void
    {
        self::assertSame(
            ContentHash::of(['title' => 'A', 'meta_title' => null]),
            ContentHash::of(['meta_title' => '', 'title' => 'A'])
        );
        self::assertNotSame(ContentHash::of(['title' => 'A']), ContentHash::of(['title' => 'B']));
    }

    public function testUntouchedEntityIsUpdatedWhenTheProfileChanged(): void
    {
        self::assertSame(ContentHash::UPDATE, ContentHash::decide('old', 'old', 'new'));
    }

    public function testEditedEntityIsLeftAlone(): void
    {
        self::assertSame(ContentHash::MERCHANT, ContentHash::decide('old', 'edited', 'new'));
    }

    public function testEntityWithoutStoredHashIsLeftAloneUnlessItMatches(): void
    {
        self::assertSame(ContentHash::MERCHANT, ContentHash::decide(null, 'old', 'new'));
        self::assertSame(ContentHash::ADOPT, ContentHash::decide(null, 'new', 'new'));
    }

    public function testMatchingEntityIsCurrentOrAdopted(): void
    {
        self::assertSame(ContentHash::CURRENT, ContentHash::decide('new', 'new', 'new'));
        self::assertSame(ContentHash::ADOPT, ContentHash::decide('edited', 'new', 'new'));
    }
}

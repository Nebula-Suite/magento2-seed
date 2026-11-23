<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

class FrontendDiTest extends TestCase
{
    /**
     * Full Page Cache saves the page in its own after plugin on ResultInterface (sortOrder 0, after plugins run in
     * ascending order), so the marker must be written by an earlier one or a cache hit never carries it.
     */
    public function testRenderedStoreMarkerIsWrittenBeforeFullPageCacheSavesThePage(): void
    {
        $di = simplexml_load_file(__DIR__ . '/../../../etc/frontend/di.xml');
        $plugin = $di->xpath('//plugin[@name="siteation_seed_record_rendered_store"]')[0];

        self::assertLessThan(0, (int) $plugin['sortOrder']);
    }
}

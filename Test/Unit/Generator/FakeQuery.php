<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Search\Model\Query;

/** A search query that skips the framework constructor and keeps its data in memory. */
class FakeQuery extends Query
{
    public function __construct()
    {
    }
}

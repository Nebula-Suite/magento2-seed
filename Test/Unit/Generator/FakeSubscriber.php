<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Newsletter\Model\Subscriber;

/** A subscriber that skips the framework constructor and keeps its data in memory. */
class FakeSubscriber extends Subscriber
{
    public function __construct()
    {
    }
}

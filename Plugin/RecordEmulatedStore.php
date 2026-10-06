<?php

declare(strict_types=1);

namespace Siteation\Seed\Plugin;

use Magento\Store\Model\App\Emulation;
use Siteation\Seed\Model\Switcher\RenderedStore;

/**
 * Records each store the storefront emulates so the switcher bar can mark the store a response was
 * rendered for, not the one the request resolved to.
 */
class RecordEmulatedStore
{
    public function __construct(private readonly RenderedStore $renderedStore)
    {
    }

    /**
     * @param Emulation $subject
     * @param mixed $result
     * @param int|string $storeId
     * @return void
     */
    public function afterStartEnvironmentEmulation(Emulation $subject, $result, $storeId): void
    {
        $this->renderedStore->set((int) $storeId);
    }
}

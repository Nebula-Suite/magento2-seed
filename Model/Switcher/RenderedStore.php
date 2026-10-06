<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Switcher;

/**
 * Remembers the store a request was last rendered for under store emulation, because emulation has
 * ended by the time the response is sent and the store manager is back on the request store.
 */
class RenderedStore
{
    private ?int $storeId = null;

    public function set(int $storeId): void
    {
        $this->storeId = $storeId;
    }

    public function get(): ?int
    {
        return $this->storeId;
    }
}

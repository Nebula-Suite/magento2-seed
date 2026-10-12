<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Catalog;

use Magento\InventoryApi\Api\Data\SourceItemExtensionInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;

class FakeSourceItem implements SourceItemInterface
{
    private ?string $sku = null;
    private ?string $sourceCode = null;
    private ?float $quantity = null;
    private ?int $status = null;

    public function getSku(): ?string
    {
        return $this->sku;
    }

    public function setSku(?string $sku): void
    {
        $this->sku = $sku;
    }

    public function getSourceCode(): ?string
    {
        return $this->sourceCode;
    }

    public function setSourceCode(?string $sourceCode): void
    {
        $this->sourceCode = $sourceCode;
    }

    public function getQuantity(): ?float
    {
        return $this->quantity;
    }

    public function setQuantity(?float $quantity): void
    {
        $this->quantity = $quantity;
    }

    public function getStatus(): ?int
    {
        return $this->status;
    }

    public function setStatus(?int $status): void
    {
        $this->status = $status;
    }

    public function getExtensionAttributes(): ?SourceItemExtensionInterface
    {
        return null;
    }

    public function setExtensionAttributes(?SourceItemExtensionInterface $extensionAttributes): void
    {
    }
}

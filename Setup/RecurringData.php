<?php

declare(strict_types=1);

namespace Siteation\Seed\Setup;

use Magento\Framework\Setup\InstallDataInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Siteation\Seed\Model\Activation\ActivationReapplier;

/**
 * Runs on every setup:upgrade, so a composer update that changes a profile's shipped activation
 * defaults reaches stores already seeded from it.
 */
class RecurringData implements InstallDataInterface
{
    public function __construct(private readonly ActivationReapplier $reapplier)
    {
    }

    /**
     * @param ModuleDataSetupInterface $setup
     * @param ModuleContextInterface $context
     * @return void
     */
    public function install(ModuleDataSetupInterface $setup, ModuleContextInterface $context): void
    {
        $this->reapplier->reapply();
    }
}

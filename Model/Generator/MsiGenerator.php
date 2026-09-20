<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\InventoryApi\Api\Data\SourceInterfaceFactory;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Extra MSI sources from extras.msi, with source items for a slice of the profile's products, so
 * the Sources grid and per-source quantities have data. The sources are deliberately NOT linked to
 * any stock: linked sources change salable-quantity aggregation for the whole install, and a seed
 * profile must never alter how pre-existing catalog stock is computed. Tracked for teardown.
 */
class MsiGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly SourceInterfaceFactory $sourceFactory,
        private readonly SourceRepositoryInterface $sourceRepository,
        private readonly SourceItemInterfaceFactory $sourceItemFactory,
        private readonly SourceItemsSaveInterface $sourceItemsSave,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'msi';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['msi'] ?? []);
        $sources = (array) ($config['sources'] ?? []);
        if ($sources === []) {
            $output->writeln('  <comment>No MSI config; skipping.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();
        $createdSources = [];
        foreach ($sources as $sourceData) {
            $sourceData = (array) $sourceData;
            $code = (string) ($sourceData['code'] ?? '');
            if ($code === '') {
                continue;
            }
            if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_MSI_SOURCE, $code) === null) {
                $source = $this->sourceFactory->create();
                $source->setSourceCode($code);
                $source->setName((string) ($sourceData['name'] ?? $code));
                $source->setEnabled(true);
                $source->setCountryId((string) ($sourceData['country'] ?? 'NL'));
                $source->setPostcode((string) ($sourceData['postcode'] ?? '0000'));
                $this->sourceRepository->save($source);
                $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_MSI_SOURCE, $code, $code);
            }
            $createdSources[] = $code;
        }

        $items = [];
        $qty = (float) ($config['qty'] ?? 25);
        $productSlice = array_slice(
            $this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_PRODUCT),
            0,
            (int) ($config['products'] ?? 10)
        );
        foreach ($productSlice as $i => $entry) {
            foreach ($createdSources as $code) {
                $item = $this->sourceItemFactory->create();
                $item->setSourceCode($code);
                $item->setSku($entry['natural_key']);
                $item->setQuantity($qty + $i);
                $item->setStatus(1);
                $items[] = $item;
            }
        }
        if ($items !== []) {
            $this->sourceItemsSave->execute($items);
        }

        $output->writeln(sprintf(
            '  <info>%d MSI source(s), %d source item(s).</info>',
            count($createdSources),
            count($items)
        ));
    }
}

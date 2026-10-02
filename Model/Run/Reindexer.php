<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Run;

use Magento\Framework\Indexer\IndexerRegistry;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rebuilds the indexers a seed run leaves stale, so a generated store shows products without a
 * manual indexer:reindex. Indexers this install does not have (inventory without MSI) are skipped.
 * Order matters: the price index leaves out products that have no stock status yet.
 */
class Reindexer
{
    /**
     * @param IndexerRegistry $indexerRegistry
     * @param string[] $indexerIds Indexer ids to rebuild, in order.
     */
    public function __construct(
        private readonly IndexerRegistry $indexerRegistry,
        private readonly array $indexerIds = []
    ) {
    }

    /**
     * @param OutputInterface $output
     * @return string[] Ids of the indexers that were rebuilt.
     */
    public function reindex(OutputInterface $output): array
    {
        $rebuilt = [];
        foreach ($this->indexerIds as $id) {
            try {
                $indexer = $this->indexerRegistry->get($id);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $output->writeln('Reindex: <comment>' . $id . '</comment>');
            $indexer->reindexAll();
            $rebuilt[] = $id;
        }

        return $rebuilt;
    }
}

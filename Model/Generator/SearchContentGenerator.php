<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Framework\App\ResourceConnection;
use Magento\Search\Api\Data\SynonymGroupInterfaceFactory;
use Magento\Search\Api\SynonymGroupRepositoryInterface;
use Magento\Search\Model\QueryFactory;
use Magento\Search\Model\ResourceModel\Query as QueryResource;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Siteation\Seed\Model\Tracking\RowRelocator;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Search data from extras.search: popular terms (and deliberate zero-result terms, so the "no
 * results" report has rows) per store view, plus synonym groups. Both tracked for teardown.
 */
class SearchContentGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly QueryFactory $queryFactory,
        private readonly QueryResource $queryResource,
        private readonly SynonymGroupInterfaceFactory $synonymGroupFactory,
        private readonly SynonymGroupRepositoryInterface $synonymGroupRepository,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker,
        private readonly RowRelocator $relocator
    ) {
    }

    public function label(): string
    {
        return 'search-content';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['search'] ?? []);
        if ($config === []) {
            $output->writeln('  <comment>No search config; skipping.</comment>');
            return;
        }

        $store = $context->getStore();
        $viewIds = $store !== null ? array_keys($store->viewLocales) : [1];
        $primaryView = $store?->storeViewId ?? 1;
        $random = $context->sub('search');

        $terms = 0;
        foreach ((array) ($config['terms'] ?? []) as $i => $term) {
            $term = (array) $term;
            $viewId = $viewIds[$i % count($viewIds)];
            $terms += $this->ensureTerm(
                $context,
                (string) ($term['text'] ?? ''),
                (int) $viewId,
                (int) ($term['results'] ?? $random->range(1, 20)),
                (int) ($term['popularity'] ?? $random->range(5, 90))
            ) ? 1 : 0;
        }
        foreach ((array) ($config['zero_terms'] ?? []) as $i => $text) {
            $terms += $this->ensureTerm($context, (string) $text, $viewIds[$i % count($viewIds)], 0, $random->range(2, 15)) ? 1 : 0;
        }

        $synonyms = 0;
        foreach ((array) ($config['synonyms'] ?? []) as $group) {
            $synonyms += $this->ensureSynonymGroup($context, (array) $group, $primaryView) ? 1 : 0;
        }

        $output->writeln(sprintf('  <info>%d search term(s), %d synonym group(s).</info>', $terms, $synonyms));
    }

    private function ensureTerm(RunContext $context, string $text, int $storeId, int $results, int $popularity): bool
    {
        if ($text === '') {
            return false;
        }
        $naturalKey = $text . ':' . $storeId;
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_SEARCH_TERM, $naturalKey) !== null) {
            return false;
        }

        $connection = $this->resource->getConnection();
        $exists = (bool) $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('search_query'), 'query_id')
                ->where('query_text = ?', $text)
                ->where('store_id = ?', $storeId)
        );
        if ($exists) {
            return false; // a live shop's own term; not ours to track or remove
        }
        if ($this->relocator->move($profileCode, EntityTracker::TYPE_SEARCH_TERM, $text, $storeId, 'search_query', 'query_id')) {
            return false;
        }

        $query = $this->queryFactory->create();
        $query->setQueryText($text);
        $query->setStoreId($storeId);
        $query->setNumResults($results);
        $query->setPopularity($popularity);
        $query->setDisplayInTerms(1);
        $query->setIsActive(1);
        $query->setIsProcessed(1);
        $this->queryResource->save($query);

        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_SEARCH_TERM, (string) $query->getId(), $naturalKey);

        return true;
    }

    /** @param array<int, string> $words */
    private function ensureSynonymGroup(RunContext $context, array $words, int $storeId): bool
    {
        if (count($words) < 2) {
            return false;
        }
        $synonyms = implode(',', array_map('strval', $words));
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_SYNONYM_GROUP, $synonyms) !== null) {
            return false;
        }

        $group = $this->synonymGroupFactory->create();
        $group->setSynonymGroup($synonyms);
        $group->setStoreId($storeId);
        $group->setWebsiteId(0);
        $saved = $this->synonymGroupRepository->save($group);

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_SYNONYM_GROUP,
            (string) $saved->getGroupId(),
            $synonyms
        );

        return true;
    }
}

<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Generator;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Review\Model\RatingFactory;
use Magento\Review\Model\Review;
use Magento\Review\Model\ReviewFactory;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Product reviews with rating votes from extras.reviews, written by the profile's customers plus a
 * few guests, in approved and pending state so both review grids have rows. Votes go to whatever
 * rating definitions the install has (Quality/Value/Price on a stock install). Tracked; the review
 * row cascades its detail, store assignment and votes.
 */
class ReviewGenerator implements GeneratorInterface
{
    private const TITLES = [
        'Does what it promises',
        'Better than expected',
        'Solid buy',
        'Would order again',
        'Good value',
        'Exactly as pictured',
    ];

    private const BODIES = [
        'Arrived quickly and works exactly as described. No complaints so far.',
        'The quality is noticeably better than similar products I have tried.',
        'Simple, well made, and the price is fair. Recommended.',
        'Second one I bought, this time as a gift. Still happy with it.',
        'Took a while to get used to, but now I use it daily.',
    ];

    public function __construct(
        private readonly ReviewFactory $reviewFactory,
        private readonly RatingFactory $ratingFactory,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker,
        private readonly ProductCollectionFactory $productCollectionFactory
    ) {
    }

    public function label(): string
    {
        return 'reviews';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['reviews'] ?? []);
        $count = (int) ($config['count'] ?? 0);
        if ($count < 1) {
            $output->writeln('  <comment>No review config; skipping.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();
        $products = $this->reviewableProductIds($profileCode);
        $customers = $this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_CUSTOMER);
        $firstNames = $this->customerFirstNames($customers);
        $titles = (array) ($config['titles'] ?? self::TITLES);
        $bodies = (array) ($config['bodies'] ?? self::BODIES);
        if ($products === []) {
            $output->writeln('  <comment>No products to review.</comment>');
            return;
        }

        $store = $context->getStore();
        $storeIds = $store !== null ? array_keys($store->viewLocales) : [1];
        $primaryView = $store?->storeViewId ?? 1;
        $pendingEvery = max(2, (int) round(1 / max(0.01, (float) ($config['pending_share'] ?? 0.25))));
        $ratings = $this->ratingOptionMap();

        $created = 0;
        $votes = 0;
        for ($i = 0; $i < $count; $i++) {
            $naturalKey = 'qa-review-' . ($i + 1);
            if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_REVIEW, $naturalKey) !== null) {
                continue;
            }

            $random = $context->sub('review:' . $i);
            $productId = $random->pick($products);
            $customerId = $customers !== [] && $i % 3 !== 2
                ? (int) $customers[$i % count($customers)]['entity_id']
                : null;

            $review = $this->reviewFactory->create();
            $review->setEntityId($review->getEntityIdByCode(Review::ENTITY_PRODUCT_CODE))
                ->setEntityPkValue($productId)
                ->setStatusId($i % $pendingEvery === $pendingEvery - 1 ? Review::STATUS_PENDING : Review::STATUS_APPROVED)
                ->setTitle($random->pick($titles))
                ->setDetail($random->pick($bodies))
                ->setNickname(($customerId !== null ? $firstNames[$customerId] ?? null : null) ?? 'Guest ' . ($i + 1))
                ->setCustomerId($customerId)
                ->setStoreId($primaryView)
                ->setStores($storeIds);
            $review->save();

            $score = $random->range(3, 5);
            foreach ($ratings as $ratingId => $optionsByValue) {
                if (!isset($optionsByValue[$score])) {
                    continue;
                }
                $this->ratingFactory->create()
                    ->setRatingId($ratingId)
                    ->setReviewId((int) $review->getId())
                    ->addOptionVote($optionsByValue[$score], $productId);
                $votes++;
            }
            $review->aggregate();

            $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_REVIEW, (string) $review->getId(), $naturalKey);
            $created++;
        }

        $output->writeln(sprintf('  <info>%d review(s), %d rating vote(s).</info>', $created, $votes));
    }

    /**
     * The profile's tracked products a shopper can see, so no review lands on a configurable's
     * hidden child or on a SKU the import never created.
     *
     * @return int[]
     */
    private function reviewableProductIds(string $profileCode): array
    {
        $tracked = array_filter(array_map(
            'intval',
            array_column($this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_PRODUCT), 'entity_id')
        ));
        if ($tracked === []) {
            return [];
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addFieldToFilter('entity_id', ['in' => array_values($tracked)])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        $ids = array_map('intval', $collection->getAllIds());
        sort($ids);

        return $ids;
    }

    /**
     * @param array<int, array{entity_id:string, natural_key:string}> $customers
     * @return array<int, string> customer id => first name
     */
    private function customerFirstNames(array $customers): array
    {
        if ($customers === []) {
            return [];
        }

        $connection = $this->resource->getConnection();

        return array_map('strval', $connection->fetchPairs(
            $connection->select()
                ->from($this->resource->getTableName('customer_entity'), ['entity_id', 'firstname'])
                ->where('entity_id IN (?)', array_map('intval', array_column($customers, 'entity_id')))
        ));
    }

    /**
     * The install's product-review rating definitions with their option ids per score value.
     *
     * @return array<int, array<int, int>> rating_id => [value => option_id]
     */
    private function ratingOptionMap(): array
    {
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['o' => $this->resource->getTableName('rating_option')], ['rating_id', 'option_id', 'value'])
                ->join(
                    ['r' => $this->resource->getTableName('rating')],
                    'r.rating_id = o.rating_id',
                    []
                )
                ->join(
                    ['e' => $this->resource->getTableName('rating_entity')],
                    'e.entity_id = r.entity_id AND e.entity_code = ' . $connection->quote('product'),
                    []
                )
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['rating_id']][(int) $row['value']] = (int) $row['option_id'];
        }

        return $map;
    }
}

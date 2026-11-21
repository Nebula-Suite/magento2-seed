<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Framework\Model\AbstractModel;
use Magento\Newsletter\Model\ResourceModel\Subscriber as SubscriberResource;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;
use Magento\Search\Model\Query;
use Magento\Search\Model\QueryFactory;
use Magento\Search\Model\ResourceModel\Query as QueryResource;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\NewsletterGenerator;
use Siteation\Seed\Model\Generator\SearchContentGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Tracking\RowRelocator;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * An upgrade that adds store views must leave the same subscribers and search terms a fresh run with
 * those views creates, not a second copy next to the first.
 */
class ViewGrowthDuplicatesTest extends TestCase
{
    private const VIEWS = [10, 11, 12, 13, 14];

    public function testGuestSubscribersMoveInsteadOfDuplicatingWhenViewsGrow(): void
    {
        $fresh = $this->shop();
        $this->subscribe($fresh, self::VIEWS);

        $upgraded = $this->shop();
        $this->subscribe($upgraded, [10]);
        $this->subscribe($upgraded, self::VIEWS);

        self::assertSame(10, $fresh->count('newsletter_subscriber'));
        self::assertSame($fresh->count('newsletter_subscriber'), $upgraded->count('newsletter_subscriber'));
        self::assertSame(
            $this->pairs($fresh, 'newsletter_subscriber', 'subscriber_email'),
            $this->pairs($upgraded, 'newsletter_subscriber', 'subscriber_email')
        );
    }

    public function testSubscriberTheProfileDoesNotOwnStaysWhereItIs(): void
    {
        $shop = $this->shop();
        $shop->insert('newsletter_subscriber', ['subscriber_email' => 'qa-news-1@example.com', 'store_id' => 10], 'subscriber_id');
        $this->subscribe($shop, self::VIEWS);

        self::assertSame(1, $this->rowsFor($shop, 'newsletter_subscriber', 'subscriber_email', 'qa-news-1@example.com', 10));
    }

    public function testSearchTermsMoveInsteadOfDuplicatingWhenViewsGrow(): void
    {
        $fresh = $this->shop();
        $this->searchTerms($fresh, self::VIEWS);

        $upgraded = $this->shop();
        $this->searchTerms($upgraded, [10]);
        $this->searchTerms($upgraded, self::VIEWS);

        self::assertSame(12, $fresh->count('search_query'));
        self::assertSame($fresh->count('search_query'), $upgraded->count('search_query'));
        self::assertSame(
            $this->pairs($fresh, 'search_query', 'query_text'),
            $this->pairs($upgraded, 'search_query', 'query_text')
        );
    }

    private function shop(): InMemoryShop
    {
        return new InMemoryShop(fn (string $class): object => $this->createMock($class));
    }

    /**
     * @param InMemoryShop $shop
     * @param int[] $views
     * @return void
     */
    private function subscribe(InMemoryShop $shop, array $views): void
    {
        $factory = $this->createStub(SubscriberFactory::class);
        $factory->method('create')->willReturnCallback(static fn (): Subscriber => new FakeSubscriber());
        $resource = $this->createStub(SubscriberResource::class);
        $resource->method('save')->willReturnCallback(
            static function (AbstractModel $subscriber) use ($shop, $resource): SubscriberResource {
                $id = $shop->insert('newsletter_subscriber', [
                    'subscriber_email' => $subscriber->getData('subscriber_email'),
                    'store_id' => $subscriber->getData('store_id'),
                ], 'subscriber_id');
                $subscriber->setId($id);

                return $resource;
            }
        );
        $tracker = $shop->tracker();
        $generator = new NewsletterGenerator(
            $factory,
            $resource,
            $this->createStub(\Magento\Newsletter\Model\TemplateFactory::class),
            $this->createStub(\Magento\Newsletter\Model\ResourceModel\Template::class),
            $this->createStub(\Magento\Newsletter\Model\QueueFactory::class),
            $this->createStub(\Magento\Newsletter\Model\ResourceModel\Queue::class),
            $this->createStub(\Magento\Customer\Api\CustomerRepositoryInterface::class),
            $shop->resource(),
            $tracker,
            new RowRelocator($shop->resource(), $tracker)
        );

        $method = new \ReflectionMethod($generator, 'subscribeGuests');
        $method->invoke($generator, $this->context($views), ['guests' => 10], $views);
    }

    /**
     * @param InMemoryShop $shop
     * @param int[] $views
     * @return void
     */
    private function searchTerms(InMemoryShop $shop, array $views): void
    {
        $factory = $this->createStub(QueryFactory::class);
        $factory->method('create')->willReturnCallback(static fn (): Query => new FakeQuery());
        $resource = $this->createStub(QueryResource::class);
        $resource->method('save')->willReturnCallback(
            static function (AbstractModel $query) use ($shop, $resource): QueryResource {
                $id = $shop->insert('search_query', [
                    'query_text' => $query->getData('query_text'),
                    'store_id' => $query->getData('store_id'),
                ], 'query_id');
                $query->setId($id);

                return $resource;
            }
        );
        $tracker = $shop->tracker();
        $generator = new SearchContentGenerator(
            $factory,
            $resource,
            $this->createStub(\Magento\Search\Api\Data\SynonymGroupInterfaceFactory::class),
            $this->createStub(\Magento\Search\Api\SynonymGroupRepositoryInterface::class),
            $shop->resource(),
            $tracker,
            new RowRelocator($shop->resource(), $tracker)
        );

        $terms = [];
        for ($i = 1; $i <= 8; $i++) {
            $terms[] = ['text' => 'term ' . $i, 'results' => 3, 'popularity' => 10];
        }
        $context = $this->context($views, ['search' => ['terms' => $terms, 'zero_terms' => ['none a', 'none b', 'none c', 'none d']]]);
        $generator->generate($context, new BufferedOutput());
    }

    /**
     * @param int[] $views
     * @param array<string, mixed> $extras
     * @return RunContext
     */
    private function context(array $views, array $extras = []): RunContext
    {
        $locales = [];
        foreach ($views as $view) {
            $locales[$view] = 'en_US';
        }
        $context = new RunContext('run-1', 1, new Profile(['code' => 'sample', 'extras' => $extras], '/srv/seed/sample'), '2026-01-01', new SeededRandom(1));
        $context->setStore(new StoreContext(1, 1, $views[0], 2, [1], $locales));

        return $context;
    }

    /**
     * @param InMemoryShop $shop
     * @param string $table
     * @param string $subjectColumn
     * @return string[] "subject@store" sorted
     */
    private function pairs(InMemoryShop $shop, string $table, string $subjectColumn): array
    {
        $pairs = array_map(
            static fn (array $row): string => $row[$subjectColumn] . '@' . $row['store_id'],
            $shop->tables[$table] ?? []
        );
        sort($pairs);

        return $pairs;
    }

    private function rowsFor(InMemoryShop $shop, string $table, string $subjectColumn, string $subject, int $store): int
    {
        return count(array_filter(
            $shop->tables[$table] ?? [],
            static fn (array $row): bool => $row[$subjectColumn] === $subject && (int) $row['store_id'] === $store
        ));
    }
}

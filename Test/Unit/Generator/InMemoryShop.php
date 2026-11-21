<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Tracking\EntityTracker;

/**
 * A database and tracker held in arrays, enough for the per view generators' lookups, updates and
 * tracker calls, so a test can run a generator twice against the same state.
 */
final class InMemoryShop
{
    /** @var array<string, array<int, array<string, mixed>>> table => id => row */
    public array $tables = [];

    /** @var array<int, array{profile: string, type: string, entity_id: string, natural_key: string}> */
    public array $tracked = [];

    /** @var \SplObjectStorage<Select, \ArrayObject> */
    public \SplObjectStorage $queries;

    private int $nextId = 1;

    public function __construct(private readonly TestCase $test)
    {
        $this->queries = new \SplObjectStorage();
    }

    public function nextId(): int
    {
        return $this->nextId++;
    }

    /**
     * @param string $table
     * @param array<string, mixed> $row
     * @param string $idColumn
     * @return int
     */
    public function insert(string $table, array $row, string $idColumn): int
    {
        $id = $this->nextId();
        $this->tables[$table][$id] = $row + [$idColumn => $id];

        return $id;
    }

    /**
     * @param string $table
     * @return int
     */
    public function count(string $table): int
    {
        return count($this->tables[$table] ?? []);
    }

    public function resource(): ResourceConnection
    {
        $shop = $this;
        $connection = $this->test->getMockBuilder(AdapterInterface::class)->getMock();
        $connection->method('select')->willReturnCallback(function () use ($shop) {
            $query = new \ArrayObject(['table' => '', 'column' => '', 'where' => []]);
            $select = $shop->test->getMockBuilder(Select::class)->disableOriginalConstructor()->getMock();
            $select->method('from')->willReturnCallback(function (string $table, string $column) use ($select, $query) {
                $query['table'] = $table;
                $query['column'] = $column;

                return $select;
            });
            $select->method('where')->willReturnCallback(function (string $condition, $value) use ($select, $query) {
                $where = $query['where'];
                $where[substr($condition, 0, -4)] = $value;
                $query['where'] = $where;

                return $select;
            });
            $shop->queries->attach($select, $query);

            return $select;
        });
        $connection->method('fetchOne')->willReturnCallback(function ($select) use ($shop) {
            $query = $shop->queries[$select];
            foreach ($shop->tables[$query['table']] ?? [] as $row) {
                if ($shop->matches($row, $query['where'])) {
                    return $row[$query['column']];
                }
            }

            return false;
        });
        $connection->method('update')->willReturnCallback(function (string $table, array $bind, array $where) use ($shop): int {
            $conditions = [];
            foreach ($where as $condition => $value) {
                $conditions[substr($condition, 0, -4)] = $value;
            }
            $changed = 0;
            foreach ($shop->tables[$table] ?? [] as $id => $row) {
                if ($shop->matches($row, $conditions)) {
                    $shop->tables[$table][$id] = $bind + $row;
                    $changed++;
                }
            }

            return $changed;
        });

        $resource = $this->test->getMockBuilder(ResourceConnection::class)->disableOriginalConstructor()->getMock();
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return $resource;
    }

    public function tracker(): EntityTracker
    {
        $shop = $this;
        $tracker = $this->test->getMockBuilder(EntityTracker::class)->disableOriginalConstructor()->getMock();
        $tracker->method('record')->willReturnCallback(
            function (string $run, string $profile, string $type, string $id, string $key) use ($shop): void {
                $shop->tracked[] = ['profile' => $profile, 'type' => $type, 'entity_id' => $id, 'natural_key' => $key];
            }
        );
        $tracker->method('findEntityId')->willReturnCallback(
            function (string $profile, string $type, string $key) use ($shop): ?string {
                foreach ($shop->tracked as $entry) {
                    if ($entry['profile'] === $profile && $entry['type'] === $type && $entry['natural_key'] === $key) {
                        return $entry['entity_id'];
                    }
                }

                return null;
            }
        );
        $tracker->method('entriesOfType')->willReturnCallback(
            function (string $profile, string $type) use ($shop): array {
                return array_values(array_filter(
                    $shop->tracked,
                    static fn (array $entry): bool => $entry['profile'] === $profile && $entry['type'] === $type
                ));
            }
        );
        $tracker->method('rename')->willReturnCallback(
            function (string $profile, string $type, string $id, string $key) use ($shop): void {
                foreach ($shop->tracked as $i => $entry) {
                    if ($entry['profile'] === $profile && $entry['type'] === $type && $entry['entity_id'] === $id) {
                        $shop->tracked[$i]['natural_key'] = $key;
                    }
                }
            }
        );

        return $tracker;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $conditions column => wanted value
     * @return bool
     */
    public function matches(array $row, array $conditions): bool
    {
        foreach ($conditions as $column => $value) {
            if (!array_key_exists($column, $row) || (string) $row[$column] !== (string) $value) {
                return false;
            }
        }

        return true;
    }
}

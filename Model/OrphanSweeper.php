<?php

declare(strict_types=1);

namespace Siteation\Seed\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Finds and removes sales residue that no tracking row points to any more, which seed:clean by run or
 * profile cannot reach: reservations of orders that no longer exist, and quotes of deleted customers
 * that no order used.
 *
 * A seed run leaves no marker on a quote, so "seed created" is inferred from what a storefront visit can
 * never produce: a quote whose customer is gone and that carries no remote IP (the storefront always
 * records one). Guest quotes and quotes of existing customers are never matched.
 */
class OrphanSweeper
{
    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * @return array{reservations: int, quotes: int}
     */
    public function count(): array
    {
        $connection = $this->resource->getConnection();

        return [
            'reservations' => (int) $connection->fetchOne('SELECT COUNT(*) ' . $this->reservationFilter()),
            'quotes' => (int) $connection->fetchOne('SELECT COUNT(*) ' . $this->quoteFilter()),
        ];
    }

    /**
     * Deletes both sets in one transaction, by id in batches (MySQL cannot delete from a table it
     * also selects from in a subquery).
     *
     * @return array{reservations: int, quotes: int} Rows deleted.
     */
    public function sweep(): array
    {
        $connection = $this->resource->getConnection();
        $reservations = $connection->fetchCol('SELECT r.reservation_id ' . $this->reservationFilter());
        $quotes = $connection->fetchCol('SELECT q.entity_id ' . $this->quoteFilter());

        $connection->beginTransaction();
        try {
            $this->deleteByIds($this->table('inventory_reservation'), 'reservation_id', $reservations);
            $this->deleteByIds($this->table('quote'), 'entity_id', $quotes);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return ['reservations' => count($reservations), 'quotes' => count($quotes)];
    }

    /**
     * @param array<int|string> $ids
     */
    private function deleteByIds(string $table, string $column, array $ids): void
    {
        foreach (array_chunk($ids, 1000) as $batch) {
            $this->resource->getConnection()->delete($table, [$column . ' IN (?)' => $batch]);
        }
    }

    private function reservationFilter(): string
    {
        $type = $this->metadata('object_type');
        $increment = $this->metadata('object_increment_id');

        return sprintf(
            'FROM %s r WHERE %s = \'order\' AND COALESCE(%s, \'\') <> \'\' '
            . 'AND NOT EXISTS (SELECT 1 FROM %s o WHERE o.increment_id = %s)',
            $this->table('inventory_reservation'),
            $type,
            $increment,
            $this->table('sales_order'),
            $increment
        );
    }

    private function quoteFilter(): string
    {
        return sprintf(
            'FROM %s q WHERE q.customer_id > 0 AND q.remote_ip IS NULL '
            . 'AND NOT EXISTS (SELECT 1 FROM %s c WHERE c.entity_id = q.customer_id) '
            . 'AND NOT EXISTS (SELECT 1 FROM %s o WHERE o.quote_id = q.entity_id)',
            $this->table('quote'),
            $this->table('customer_entity'),
            $this->table('sales_order')
        );
    }

    private function metadata(string $key): string
    {
        return 'JSON_UNQUOTE(JSON_EXTRACT(r.metadata, \'$.' . $key . '\'))';
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }
}

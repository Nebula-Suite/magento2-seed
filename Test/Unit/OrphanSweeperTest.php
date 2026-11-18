<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PDO;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\OrphanSweeper;

/**
 * Runs the sweeper's SQL against an in-memory SQLite database so the matching rules are exercised, not
 * just the query text.
 */
class OrphanSweeperTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is not available.');
        }
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->sqliteCreateFunction('JSON_UNQUOTE', static fn ($value) => $value, 1);
        $this->pdo->exec('CREATE TABLE inventory_reservation (reservation_id INTEGER PRIMARY KEY, metadata TEXT)');
        $this->pdo->exec('CREATE TABLE sales_order (entity_id INTEGER PRIMARY KEY, increment_id TEXT, quote_id INTEGER)');
        $this->pdo->exec('CREATE TABLE customer_entity (entity_id INTEGER PRIMARY KEY)');
        $this->pdo->exec('CREATE TABLE quote (entity_id INTEGER PRIMARY KEY, customer_id INTEGER, remote_ip TEXT)');
    }

    public function testCountsOnlyReservationsOfOrdersThatAreGone(): void
    {
        $this->reservation(1, 'order', '000000001');
        $this->reservation(2, 'order', '000000002');
        $this->reservation(3, 'order', '');
        $this->reservation(4, 'creditmemo', '000000009');
        $this->pdo->exec("INSERT INTO sales_order VALUES (1, '000000001', 0)");

        self::assertSame(1, $this->sweeper()->count()['reservations']);
    }

    public function testCountsOnlyQuotesOfDeletedCustomersWithoutOrderOrRemoteIp(): void
    {
        $this->pdo->exec('INSERT INTO customer_entity VALUES (10)');
        $this->pdo->exec('INSERT INTO sales_order VALUES (1, \'1\', 104)');
        $this->quote(101, 99, null);
        $this->quote(102, 10, null);
        $this->quote(103, 99, '::1');
        $this->quote(104, 99, null);
        $this->quote(105, null, null);

        self::assertSame(1, $this->sweeper()->count()['quotes']);
    }

    public function testSweepDeletesTheCountedRowsAndANewCountIsZero(): void
    {
        $this->reservation(1, 'order', '000000002');
        $this->reservation(2, 'order', '000000001');
        $this->pdo->exec("INSERT INTO sales_order VALUES (1, '000000001', 0)");
        $this->quote(101, 99, null);
        $this->quote(103, 99, '::1');
        $sweeper = $this->sweeper();

        self::assertSame(['reservations' => 1, 'quotes' => 1], $sweeper->sweep());

        self::assertSame(['reservations' => 0, 'quotes' => 0], $sweeper->count());
        self::assertSame([2], $this->pdo->query('SELECT reservation_id FROM inventory_reservation')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame([103], $this->pdo->query('SELECT entity_id FROM quote')->fetchAll(PDO::FETCH_COLUMN));
    }

    private function reservation(int $id, string $type, string $increment): void
    {
        $metadata = json_encode(['object_type' => $type, 'object_increment_id' => $increment]);
        $this->pdo->prepare('INSERT INTO inventory_reservation VALUES (?, ?)')->execute([$id, $metadata]);
    }

    private function quote(int $id, ?int $customerId, ?string $ip): void
    {
        $this->pdo->prepare('INSERT INTO quote VALUES (?, ?, ?)')->execute([$id, $customerId, $ip]);
    }

    private function sweeper(): OrphanSweeper
    {
        $pdo = $this->pdo;
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql) => $pdo->query($sql)->fetchColumn()
        );
        $connection->method('fetchCol')->willReturnCallback(
            static fn (string $sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN)
        );
        $connection->method('delete')->willReturnCallback(
            static function (string $table, array $where) use ($pdo): int {
                $column = explode(' ', (string) array_key_first($where))[0];
                $ids = implode(',', array_map('intval', reset($where)));

                return $pdo->exec(sprintf('DELETE FROM %s WHERE %s IN (%s)', $table, $column, $ids));
            }
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new OrphanSweeper($resource);
    }
}

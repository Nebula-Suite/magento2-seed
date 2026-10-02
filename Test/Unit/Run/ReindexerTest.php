<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Run;

use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Run\Reindexer;
use Symfony\Component\Console\Output\NullOutput;

class ReindexerTest extends TestCase
{
    public function testRebuildsEachKnownIndexerInOrder(): void
    {
        $order = [];
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturnCallback(function (string $id) use (&$order): IndexerInterface {
            $indexer = $this->createMock(IndexerInterface::class);
            $indexer->expects(self::once())->method('reindexAll')->willReturnCallback(
                function () use (&$order, $id): void {
                    $order[] = $id;
                }
            );
            return $indexer;
        });

        $rebuilt = (new Reindexer($registry, ['a', 'b']))->reindex(new NullOutput());

        self::assertSame(['a', 'b'], $rebuilt);
        self::assertSame(['a', 'b'], $order);
    }

    public function testSkipsIndexersTheInstallDoesNotHave(): void
    {
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturnCallback(function (string $id): IndexerInterface {
            if ($id === 'inventory') {
                throw new \InvalidArgumentException('inventory indexer does not exist.');
            }
            return $this->createStub(IndexerInterface::class);
        });

        $rebuilt = (new Reindexer($registry, ['inventory', 'price']))->reindex(new NullOutput());

        self::assertSame(['price'], $rebuilt);
    }
}

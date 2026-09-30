<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit;

use Magento\Eav\Api\AttributeSetRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Cleaner;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class CleanerTest extends TestCase
{
    public function testRemovesEveryAttributeSetTheProfileCreated(): void
    {
        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('entries')->willReturn([
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SET, 'entity_id' => '102', 'natural_key' => 'Fragrance'],
            ['entity_type' => EntityTracker::TYPE_ATTRIBUTE_SET, 'entity_id' => '101', 'natural_key' => 'Skincare'],
        ]);
        $deleted = [];
        $sets = $this->createStub(AttributeSetRepositoryInterface::class);
        $sets->method('deleteById')->willReturnCallback(function (int $id) use (&$deleted): bool {
            $deleted[] = $id;
            return true;
        });

        $removed = $this->cleaner([EntityTracker::class => $tracker, AttributeSetRepositoryInterface::class => $sets])
            ->clean('beauty', null, new NullOutput());

        self::assertSame([102, 101], $deleted);
        self::assertSame(2, $removed);
    }

    /** @param array<class-string, object> $overrides */
    private function cleaner(array $overrides): Cleaner
    {
        $arguments = [];
        foreach ((new \ReflectionClass(Cleaner::class))->getConstructor()->getParameters() as $parameter) {
            $type = (string) $parameter->getType();
            $arguments[] = $overrides[$type] ?? $this->createStub($type);
        }

        return new Cleaner(...$arguments);
    }
}

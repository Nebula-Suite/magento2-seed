<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit;

use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\ImportFactory;
use PHPUnit\Framework\TestCase;

/**
 * Guards the bootstrap's stand-ins for Magento's compile-time factories.
 */
class GeneratedFactoryStubTest extends TestCase
{
    public function testMissingFactoryCanBeStubbed(): void
    {
        $import = $this->createStub(Import::class);
        $factory = $this->createStub(ImportFactory::class);
        $factory->method('create')->willReturn($import);

        $this->assertSame($import, $factory->create());
    }

    public function testNoStubWithoutAProductClass(): void
    {
        $this->assertFalse(class_exists('Siteation\\Seed\\DoesNotExistFactory'));
    }
}

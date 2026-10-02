<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Run;

use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Run\ProfileLock;
use Siteation\Seed\Model\Run\ProfileLockedException;

class ProfileLockTest extends TestCase
{
    public function testRunsWorkAndReleasesTheLock(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::once())->method('lock')->with('siteation_seed_profile_beauty', 0)->willReturn(true);
        $locks->expects(self::once())->method('unlock')->with('siteation_seed_profile_beauty');

        self::assertSame(5, (new ProfileLock($locks))->run('beauty', fn (): int => 5));
    }

    public function testFailsFastWhenAnotherRunHoldsTheProfile(): void
    {
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(false);
        $ran = false;

        try {
            (new ProfileLock($locks))->run('beauty', function () use (&$ran): void {
                $ran = true;
            });
            self::fail('Expected ProfileLockedException.');
        } catch (ProfileLockedException $e) {
            self::assertStringContainsString('beauty', $e->getMessage());
        }
        self::assertFalse($ran);
    }

    public function testReleasesTheLockWhenTheWorkThrows(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $locks->expects(self::once())->method('unlock');

        $this->expectException(\LogicException::class);
        (new ProfileLock($locks))->run('beauty', function (): void {
            throw new \LogicException('boom');
        });
    }
}

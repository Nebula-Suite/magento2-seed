<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit;

use Magento\Framework\App\State;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Console\Command\Clean;
use Siteation\Seed\Model\Cleaner;
use Siteation\Seed\Model\Media\MediaArchive;
use Siteation\Seed\Model\OrphanSweeper;
use Siteation\Seed\Model\Run\ProfileLock;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class CleanCommandTest extends TestCase
{
    public function testCleanByRunIsRefusedWhileAGenerateHoldsTheProfile(): void
    {
        $cleaner = $this->createMock(Cleaner::class);
        $cleaner->expects(self::never())->method('clean');
        $output = new BufferedOutput();

        $status = $this->command($cleaner, ['beauty'], ['siteation_seed_profile_beauty'])
            ->run(new ArrayInput(['--run' => 'abc123']), $output);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('beauty', $output->fetch());
    }

    public function testCleanByRunRunsWhenTheProfileIsFree(): void
    {
        $cleaner = $this->createMock(Cleaner::class);
        $cleaner->expects(self::once())->method('clean')->with(null, 'abc123')->willReturn(0);

        $status = $this->command($cleaner, ['beauty'], [])
            ->run(new ArrayInput(['--run' => 'abc123']), new BufferedOutput());

        self::assertSame(Command::SUCCESS, $status);
    }

    public function testCleanByRunReleasesTheProfileLockAfterwards(): void
    {
        $held = [];
        $cleaner = $this->createStub(Cleaner::class);

        $this->command($cleaner, ['beauty'], [], $held)
            ->run(new ArrayInput(['--run' => 'abc123']), new BufferedOutput());

        self::assertSame([], $held);
    }

    public function testOrphansIsADryRunByDefault(): void
    {
        $sweeper = $this->createMock(OrphanSweeper::class);
        $sweeper->method('count')->willReturn(['reservations' => 7, 'quotes' => 3]);
        $sweeper->expects(self::never())->method('sweep');
        $cleaner = $this->createMock(Cleaner::class);
        $cleaner->expects(self::never())->method('clean');
        $output = new BufferedOutput();

        $held = [];
        $status = $this->command($cleaner, [], [], $held, $sweeper)->run(new ArrayInput(['--orphans' => true]), $output);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('7 orphan reservation(s), 3 orphan quote(s)', $output->fetch());
    }

    public function testOrphansApplyDeletes(): void
    {
        $sweeper = $this->createMock(OrphanSweeper::class);
        $sweeper->expects(self::never())->method('count');
        $sweeper->expects(self::once())->method('sweep')->willReturn(['reservations' => 7, 'quotes' => 3]);
        $output = new BufferedOutput();

        $held = [];
        $this->command($this->createStub(Cleaner::class), [], [], $held, $sweeper)
            ->run(new ArrayInput(['--orphans' => true, '--apply' => true]), $output);

        self::assertStringContainsString('Deleted 7 orphan reservation(s), 3 orphan quote(s)', $output->fetch());
    }

    public function testApplyWithoutOrphansIsRefused(): void
    {
        $sweeper = $this->createMock(OrphanSweeper::class);
        $sweeper->expects(self::never())->method('sweep');

        $held = [];
        $status = $this->command($this->createStub(Cleaner::class), [], [], $held, $sweeper)
            ->run(new ArrayInput(['--apply' => true]), new BufferedOutput());

        self::assertSame(Command::FAILURE, $status);
    }

    public function testOrphansCannotBeCombinedWithAProfile(): void
    {
        $sweeper = $this->createMock(OrphanSweeper::class);
        $sweeper->expects(self::never())->method('sweep');

        $held = [];
        $status = $this->command($this->createStub(Cleaner::class), [], [], $held, $sweeper)
            ->run(new ArrayInput(['--orphans' => true, '--profile' => 'beauty']), new BufferedOutput());

        self::assertSame(Command::FAILURE, $status);
    }

    /**
     * @param string[] $runProfiles Profiles the tracker reports for the run.
     * @param string[] $heldLocks Lock names another process already holds.
     * @param string[] $held Receives the lock names held at the end.
     */
    private function command(Cleaner $cleaner, array $runProfiles, array $heldLocks, array &$held = [], ?OrphanSweeper $sweeper = null): Clean
    {
        $held = $heldLocks;
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturnCallback(function (string $name) use (&$held): bool {
            if (in_array($name, $held, true)) {
                return false;
            }
            $held[] = $name;
            return true;
        });
        $locks->method('unlock')->willReturnCallback(function (string $name) use (&$held): bool {
            $held = array_values(array_diff($held, [$name]));
            return true;
        });

        $tracker = $this->createStub(EntityTracker::class);
        $tracker->method('profilesOfRun')->willReturn($runProfiles);

        return new Clean(
            $cleaner,
            $this->createStub(State::class),
            $this->createStub(MediaArchive::class),
            new ProfileLock($locks),
            $tracker,
            $sweeper ?? $this->createStub(OrphanSweeper::class)
        );
    }
}

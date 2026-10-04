<?php

declare(strict_types=1);

namespace Siteation\Seed\Console\Command;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Siteation\Seed\Model\Cleaner;
use Siteation\Seed\Model\Media\MediaArchive;
use Siteation\Seed\Model\Run\ProfileLock;
use Siteation\Seed\Model\Run\ProfileLockedException;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Remove the entities created by a previous generate run, by profile or by run id.
 */
class Clean extends Command
{
    public function __construct(
        private readonly Cleaner $cleaner,
        private readonly State $appState,
        private readonly MediaArchive $mediaArchive,
        private readonly ProfileLock $profileLock,
        private readonly EntityTracker $tracker,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('seed:clean');
        $this->setDescription('Remove sample data created by a previous generate run.');
        $this->addOption('profile', 'p', InputOption::VALUE_REQUIRED, 'Remove everything for this profile code.');
        $this->addOption('run', 'r', InputOption::VALUE_REQUIRED, 'Remove everything for this run id.');
        $this->addOption(
            'purge-media-cache',
            null,
            InputOption::VALUE_NONE,
            'Also delete the profile\'s downloaded media archives from this machine\'s cache.'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->setAreaCode();

        $profile = $input->getOption('profile');
        $runId = $input->getOption('run');

        if ($profile === null && $runId === null) {
            $output->writeln('<error>Provide --profile or --run.</error>');
            return Command::FAILURE;
        }
        if ($profile === null && $input->getOption('purge-media-cache')) {
            $output->writeln('<error>--purge-media-cache needs --profile.</error>');
            return Command::FAILURE;
        }

        $clean = fn (): int => $this->cleaner->clean(
            $profile !== null ? (string) $profile : null,
            $runId !== null ? (string) $runId : null,
            $output
        );

        try {
            // A run is cleaned under the lock of the profile(s) it belongs to, the one generate holds.
            $profiles = $profile !== null ? [(string) $profile] : $this->tracker->profilesOfRun((string) $runId);
            foreach (array_reverse($profiles) as $code) {
                $inner = $clean;
                $clean = fn (): int => $this->profileLock->run($code, $inner);
            }
            $clean();
        } catch (ProfileLockedException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if ($input->getOption('purge-media-cache')) {
            if ($this->mediaArchive->purge((string) $profile)) {
                $output->writeln('<info>Media cache removed.</info>');
            }
        }

        return Command::SUCCESS;
    }

    private function setAreaCode(): void
    {
        try {
            $this->appState->setAreaCode(Area::AREA_ADMINHTML);
        } catch (\Magento\Framework\Exception\LocalizedException) {
            // Area code already set for this process — fine.
        }
    }
}

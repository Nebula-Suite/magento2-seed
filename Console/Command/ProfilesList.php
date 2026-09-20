<?php

declare(strict_types=1);

namespace Siteation\Seed\Console\Command;

use Siteation\Seed\Model\Profile\ProfileLoader;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * List the bundled sample-data profiles.
 */
class ProfilesList extends Command
{
    public function __construct(
        private readonly ProfileLoader $profileLoader,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('seed:profiles:list');
        $this->setDescription('List available sample-data profiles.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $codes = $this->profileLoader->listCodes();

        if ($codes === []) {
            $output->writeln('<comment>No profiles found.</comment>');
            return Command::SUCCESS;
        }

        $output->writeln('<info>Available profiles:</info>');
        foreach ($codes as $code) {
            try {
                $label = $this->profileLoader->load($code)->getLabel();
                $output->writeln(sprintf('  - %s (%s)', $code, $label));
            } catch (\Throwable) {
                $output->writeln(sprintf('  - %s', $code));
            }
        }

        return Command::SUCCESS;
    }
}

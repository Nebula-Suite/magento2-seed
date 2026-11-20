<?php

declare(strict_types=1);

namespace Siteation\Seed\Console\Command;

use Siteation\Seed\Model\Profile\ProfileLoader;
use Siteation\Seed\Model\Profile\ProfileValidator;
use Siteation\Seed\Model\Store\ViewOwnership;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Validate a profile bundle without generating anything. Returns non-zero on invalid input. Besides
 * the file checks it refuses extra store views whose code this shop already uses for a view the
 * profile did not create.
 */
class ProfileValidate extends Command
{
    public function __construct(
        private readonly ProfileLoader $profileLoader,
        private readonly ProfileValidator $profileValidator,
        private readonly ViewOwnership $viewOwnership,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('seed:profile:validate');
        $this->setDescription('Validate a sample-data profile bundle.');
        $this->addOption('profile', 'p', InputOption::VALUE_REQUIRED, 'Profile code to validate.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $code = (string) $input->getOption('profile');
        if ($code === '') {
            $output->writeln('<error>--profile is required.</error>');
            return Command::FAILURE;
        }

        try {
            $profile = $this->profileLoader->load($code);
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $errors = $this->profileValidator->validate($profile);
        $foreign = $this->viewOwnership->foreignCodes(
            $code,
            ViewOwnership::declaredCodes((array) $profile->get('store', []))
        );
        foreach ($foreign as $viewCode) {
            $errors[] = sprintf('store.views code "%s" is already used on this shop by a view this profile did not create.', $viewCode);
        }
        if ($errors !== []) {
            $output->writeln('<error>Profile "' . $code . '" is invalid:</error>');
            foreach ($errors as $error) {
                $output->writeln('  - ' . $error);
            }
            return Command::FAILURE;
        }

        $output->writeln('<info>Profile "' . $code . '" is valid.</info>');

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Console\Command;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Siteation\Seed\Model\Cleaner;
use Siteation\Seed\Model\Generator\GeneratorPool;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Profile\ProfileLoader;
use Siteation\Seed\Model\Profile\ProfileValidator;
use Siteation\Seed\Model\Run\ProfileLock;
use Siteation\Seed\Model\Run\ProfileLockedException;
use Siteation\Seed\Model\Run\CacheCleaner;
use Siteation\Seed\Model\Run\Reindexer;
use Siteation\Seed\Model\Run\RunContextFactory;
use Siteation\Seed\Model\Store\BaseUrlCarrier;
use Siteation\Seed\Model\Store\ValetEnvWriter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Build a sample-data store from a profile + seed. Runs each generator phase in order; idempotent and
 * fully tracked for teardown.
 */
class Generate extends Command
{
    public function __construct(
        private readonly ProfileLoader $profileLoader,
        private readonly ProfileValidator $profileValidator,
        private readonly RunContextFactory $runContextFactory,
        private readonly GeneratorPool $generatorPool,
        private readonly Cleaner $cleaner,
        private readonly State $appState,
        private readonly ProfileLock $profileLock,
        private readonly Reindexer $reindexer,
        private readonly CacheCleaner $cacheCleaner,
        private readonly BaseUrlCarrier $baseUrlCarrier,
        private readonly ValetEnvWriter $hostMap,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('seed:generate');
        $this->setDescription('Generate a deterministic sample-data store from a profile.');
        $this->addOption('profile', 'p', InputOption::VALUE_REQUIRED, 'Profile code, e.g. demo or shoes.');
        $this->addOption('seed', 's', InputOption::VALUE_REQUIRED, 'Seed override (defaults to profile seed or 1).');
        $this->addOption('products', null, InputOption::VALUE_REQUIRED, 'Product count for a bulk profile (overrides products.count).');
        $this->addOption('fresh', null, InputOption::VALUE_NONE, 'Clean this profile first, then generate.');
        $this->addOption('no-reindex', null, InputOption::VALUE_NONE, 'Skip the indexer rebuild at the end.');
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Skip the production-mode guard.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->setAreaCode();

        if (!$this->guardMode($input, $output)) {
            return Command::FAILURE;
        }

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

        $products = $input->getOption('products');
        if ($products !== null && (!ctype_digit((string) $products) || (int) $products < 1)) {
            $output->writeln('<error>--products must be a positive integer.</error>');
            return Command::FAILURE;
        }
        if ($products !== null && ($profile->getProducts()['mode'] ?? null) !== 'bulk') {
            $output->writeln('<error>--products only applies to a profile whose products mode is "bulk".</error>');
            return Command::FAILURE;
        }

        $errors = $this->profileValidator->validate($profile);
        if ($errors !== []) {
            $output->writeln('<error>Profile "' . $code . '" is invalid:</error>');
            foreach ($errors as $error) {
                $output->writeln('  - ' . $error);
            }
            return Command::FAILURE;
        }

        try {
            return $this->profileLock->run($code, fn (): int => $this->generate($input, $output, $code, $profile));
        } catch (ProfileLockedException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
    }

    private function generate(InputInterface $input, OutputInterface $output, string $code, Profile $profile): int
    {
        $seedOption = $input->getOption('seed');
        $seed = $seedOption !== null ? (int) $seedOption : ($profile->getSeed() ?? 1);

        $context = $this->runContextFactory->create(
            $profile,
            $seed,
            $input->getOption('products') !== null ? (int) $input->getOption('products') : null
        );

        $output->writeln(sprintf(
            '<info>Generating "%s" (seed %d, run %s)</info>',
            $profile->getLabel(),
            $seed,
            $context->runId
        ));

        $baseUrls = [];
        if ($input->getOption('fresh')) {
            $output->writeln('Cleaning existing data for this profile first...');
            $baseUrls = $this->baseUrlCarrier->capture($code);
            $this->cleaner->clean($code, null, $output);
        }

        foreach ($this->generatorPool->getGenerators() as $generator) {
            $output->writeln('Phase: <comment>' . $generator->label() . '</comment>');
            $generator->generate($context, $output);
            if ($generator->label() === 'store' && $this->baseUrlCarrier->restore($baseUrls) > 0) {
                $output->writeln('  <info>Kept the store view base URL from before the clean.</info>');
                $this->hostMap->rebuild();
            }
        }

        if ($input->getOption('no-reindex')) {
            $output->writeln('<comment>Skipped reindex: run indexer:reindex before browsing the store.</comment>');
        } else {
            $output->writeln('Phase: <comment>Reindex</comment>');
            $this->reindexer->reindex($output);
        }

        $output->writeln('Phase: <comment>Cache</comment>');
        $this->cacheCleaner->clean($output);

        $output->writeln('<info>Done. Run id: ' . $context->runId . '</info>');
        $output->writeln('<comment>Do not run s:s:d -f.</comment>');

        return Command::SUCCESS;
    }

    /**
     * Refuse to seed fake data into a production-mode install unless explicitly forced.
     */
    private function guardMode(InputInterface $input, OutputInterface $output): bool
    {
        if ($input->getOption('force')) {
            return true;
        }

        try {
            $mode = $this->appState->getMode();
        } catch (\Exception) {
            $mode = State::MODE_DEFAULT;
        }

        if ($mode === State::MODE_PRODUCTION) {
            $output->writeln('<error>Refusing to seed fake data in production mode.</error>');
            $output->writeln('This command creates fictional customers, orders and content.');
            $output->writeln('Re-run with --force if you are certain this is a throwaway install.');
            return false;
        }

        return true;
    }

    private function setAreaCode(): void
    {
        // Crontab is Magento's area for server-side work with no user behind it. Declaring
        // adminhtml here makes admin-scoped guards (field-level product ACL among them) see an
        // admin session that holds no permissions at all, and the catalog writes are refused.
        try {
            $this->appState->setAreaCode(Area::AREA_CRONTAB);
        } catch (\Magento\Framework\Exception\LocalizedException) {
            // Area code already set for this process — fine.
        }
    }
}

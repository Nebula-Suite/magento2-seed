<?php

declare(strict_types=1);

namespace Siteation\Seed\Console\Command;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader as ModuleDirReader;
use Siteation\Seed\Model\Profile\ProfileLoader;
use Siteation\Seed\Model\Verify\DeclaredOptionsCheck;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The acceptance gate: walks etc/seed-verify.json (one line per admin grid, with the minimum
 * row count a full profile must leave behind) and fails red on any grid below its minimum.
 * A failing line is the build backlog, not noise; the programme is done when this passes
 * on a clean install after one generate run.
 */
class Verify extends Command
{
    private const MANIFEST = 'seed-verify.json';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ModuleDirReader $moduleDirReader,
        private readonly ProfileLoader $profileLoader,
        private readonly DeclaredOptionsCheck $declaredOptionsCheck,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('seed:verify');
        $this->setDescription('Check every grid in the verify manifest for its minimum row count, and profile attributes for their declared options.');
        $this->addOption('profile', 'p', InputOption::VALUE_REQUIRED, 'Check this profile\'s attributes only (default: every profile).');
        $this->addOption('all', 'a', InputOption::VALUE_NONE, 'List passing grids too, not only failures.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $checks = $this->loadManifest();
        $connection = $this->resource->getConnection();

        $failures = 0;
        foreach ($checks as $check) {
            $grid = (string) $check['grid'];
            $table = $this->resource->getTableName((string) $check['table']);
            $min = (int) $check['min'];

            if (!$connection->isTableExists($table)) {
                $output->writeln(sprintf('<error>FAIL</error>  %-55s table %s does not exist', $grid, $table));
                $failures++;
                continue;
            }

            $select = $connection->select()->from($table, ['n' => new \Zend_Db_Expr('COUNT(*)')]);
            if (!empty($check['where'])) {
                $select->where((string) $check['where']);
            }
            $count = (int) $connection->fetchOne($select);

            if ($count < $min) {
                $output->writeln(sprintf('<error>FAIL</error>  %-55s %d of %d', $grid, $count, $min));
                $failures++;
            } elseif ($input->getOption('all')) {
                $output->writeln(sprintf('<info>ok</info>    %-55s %d of %d', $grid, $count, $min));
            }
        }

        foreach ($this->declaredOptionProblems($input) as $problem) {
            $output->writeln(sprintf('<error>FAIL</error>  %s', $problem));
            $failures++;
        }

        $total = count($checks);
        if ($failures > 0) {
            $output->writeln(sprintf('<error>%d failed check(s) across %d grids.</error>', $failures, $total));
            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>All %d grids at or above minimum.</info>', $total));
        return Command::SUCCESS;
    }

    /**
     * @return string[]
     */
    private function declaredOptionProblems(InputInterface $input): array
    {
        $codes = $input->getOption('profile') !== null
            ? [(string) $input->getOption('profile')]
            : $this->profileLoader->listCodes();

        $problems = [];
        foreach ($codes as $code) {
            $problems = array_merge($problems, $this->declaredOptionsCheck->problems($this->profileLoader->load($code)));
        }

        return $problems;
    }

    /**
     * @return array<int, array{grid: string, table: string, min: int, where?: string}>
     */
    private function loadManifest(): array
    {
        $path = $this->moduleDirReader->getModuleDir(Dir::MODULE_ETC_DIR, 'Siteation_Seed')
            . '/' . self::MANIFEST;
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Cannot read verify manifest at ' . $path);
        }

        $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (!isset($decoded['checks']) || !is_array($decoded['checks'])) {
            throw new \RuntimeException('Verify manifest has no "checks" list.');
        }

        return $decoded['checks'];
    }
}

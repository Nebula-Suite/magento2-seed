<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Applies the profile's store configuration: locale and formatting, currency, payment methods,
 * shipping carriers and tax display.
 *
 * Everything is written at **store-view scope** whenever the profile defines a store, which is what
 * makes it disposable: Cleaner::deleteStoreView() already drops every core_config_data row for a
 * removed view, so a profile's configuration goes away with its storefront and no separate teardown
 * is needed. A profile with no store section falls back to default scope, and that IS global — the
 * command says so when it happens.
 *
 * Currency exchange rates are the exception: directory_currency_rate is global with no scope column,
 * so those rows are tracked individually and removed by the cleaner.
 */
class ConfigGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly WriterInterface $configWriter,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'config';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = $context->profile->get('config', []);

        if ($config === []) {
            $output->writeln('  <comment>No config section; skipping config.</comment>');
            return;
        }

        $store = $context->getStore();
        $scope = $store !== null ? ScopeInterface::SCOPE_STORES : 'default';
        $scopeId = $store?->storeViewId ?? 0;

        if ($store === null) {
            $output->writeln(
                '  <comment>Profile defines no store view, so configuration is written at default '
                . 'scope and will NOT be removed by clean.</comment>'
            );
        }

        $written = 0;

        foreach ((array) ($config['values'] ?? []) as $path => $value) {
            $this->configWriter->save((string) $path, $this->stringify($value), $scope, $scopeId);
            $written++;
        }

        $written += $this->applyCurrency(
            (array) ($config['currency'] ?? []),
            $scope,
            $scopeId,
            $context,
            $output
        );

        $output->writeln(sprintf(
            '  %d config value(s) at %s scope%s.',
            $written,
            $scope === 'default' ? 'default' : 'store-view',
            $store !== null ? ' ' . $store->storeViewId : ''
        ));
    }

    /**
     * @param array<string, mixed> $currency
     * @return int number of config values written
     */
    private function applyCurrency(
        array $currency,
        string $scope,
        int $scopeId,
        RunContext $context,
        OutputInterface $output
    ): int {
        if ($currency === []) {
            return 0;
        }

        $written = 0;
        $allow = (array) ($currency['allow'] ?? []);

        if (isset($currency['default'])) {
            $this->configWriter->save('currency/options/default', (string) $currency['default'], $scope, $scopeId);
            $written++;
        }

        if ($allow !== []) {
            $this->configWriter->save('currency/options/allow', implode(',', $allow), $scope, $scopeId);
            $written++;
        }

        // currency/options/base is website-scope in Magento; a store-view row is ignored. Write it at
        // default scope when asked, and be explicit that it is global.
        if (isset($currency['base'])) {
            $this->configWriter->save('currency/options/base', (string) $currency['base'], 'default', 0);
            $written++;
            $output->writeln(sprintf(
                '  <comment>Base currency %s set at default scope (website-scope setting, not per-profile).</comment>',
                $currency['base']
            ));
        }

        $this->applyRates((array) ($currency['rates'] ?? []), $context, $output);

        // An allowed currency with no rate makes the storefront switcher throw, so say so early
        // rather than letting it surface as a 500 later.
        $missing = $this->missingRates((string) ($currency['base'] ?? ''), $allow);

        if ($missing !== []) {
            $output->writeln(sprintf(
                '  <comment>No exchange rate for: %s. The currency switcher will fail for those.</comment>',
                implode(', ', $missing)
            ));
        }

        return $written;
    }

    /**
     * Insert only the exchange rates that do not exist yet.
     *
     * directory_currency_rate is global with no scope column, so these rows are the one piece of
     * configuration that has to be tracked individually for teardown. That makes ownership matter: a
     * row we merely overwrote is not ours to delete later, and removing it on clean would take a
     * pre-existing rate with it. So existing pairs are left exactly as they are, and only the rows
     * this run actually created get tracked.
     *
     * @param array<string, array<string, float|int|string>> $rates
     */
    private function applyRates(array $rates, RunContext $context, OutputInterface $output): void
    {
        if ($rates === []) {
            return;
        }

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('directory_currency_rate');

        $existing = [];
        foreach ($connection->fetchAll($connection->select()->from($table, ['currency_from', 'currency_to'])) as $row) {
            $existing[$row['currency_from'] . '-' . $row['currency_to']] = true;
        }

        $inserted = 0;
        $skipped = 0;

        foreach ($rates as $from => $targets) {
            foreach ((array) $targets as $to => $rate) {
                $key = strtoupper((string) $from) . '-' . strtoupper((string) $to);

                if (isset($existing[$key])) {
                    $skipped++;
                    continue;
                }

                $connection->insert($table, [
                    'currency_from' => strtoupper((string) $from),
                    'currency_to' => strtoupper((string) $to),
                    'rate' => (float) $rate,
                ]);

                $this->tracker->record(
                    $context->runId,
                    $context->profile->getCode(),
                    EntityTracker::TYPE_CURRENCY_RATE,
                    $key,
                    $key
                );

                $existing[$key] = true;
                $inserted++;
            }
        }

        if ($skipped > 0) {
            $output->writeln(sprintf(
                '  %d exchange rate(s) added, %d already existed and were left untouched.',
                $inserted,
                $skipped
            ));
        }
    }

    /**
     * @param string[] $allow
     * @return string[] allowed codes with no rate from the base currency
     */
    private function missingRates(string $base, array $allow): array
    {
        if ($base === '' || $allow === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('directory_currency_rate'), 'currency_to')
            ->where('currency_from = ?', strtoupper($base));

        $have = array_map('strtoupper', $connection->fetchCol($select));

        return array_values(array_diff(array_map('strtoupper', $allow), $have));
    }

    private function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value)) {
            return implode(',', $value);
        }

        return (string) $value;
    }
}

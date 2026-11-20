<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Activation;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;
use Siteation\Seed\Model\Profile\ProfileLoader;
use Siteation\Seed\Model\Store\ViewOwnership;
use Siteation\Seed\Model\Tracking\EntityTracker;

/**
 * Brings every seeded profile's store view up to the activation values its package ships now, so a
 * changed default reaches a running demo on setup:upgrade without a re-seed. Values a merchant set
 * by hand are left alone (see ReapplyPlan).
 */
class ActivationReapplier
{
    public function __construct(
        private readonly ProfileLoader $profileLoader,
        private readonly ActivationValues $activationValues,
        private readonly AppliedSnapshot $snapshot,
        private readonly EntityTracker $tracker,
        private readonly WriterInterface $configWriter,
        private readonly ResourceConnection $resource,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return array<string, array<string, string>> profile => path => value written
     */
    public function reapply(): array
    {
        $written = [];
        foreach ($this->profileLoader->listCodes() as $code) {
            try {
                $writes = $this->reapplyProfile($code);
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf('Seed activation re-apply skipped "%s": %s', $code, $e->getMessage()));
                continue;
            }
            if ($writes !== []) {
                $written[$code] = $writes;
            }
        }

        return $written;
    }

    /**
     * @param string $code
     * @return array<string, string> path => value written
     */
    private function reapplyProfile(string $code): array
    {
        $applied = $this->appliedPaths($code);
        if ($applied === []) {
            return [];
        }
        $profile = $this->profileLoader->load($code);
        $activation = (array) $profile->get('activation', []);
        $config = (array) $profile->get('config', []);
        if ($activation === [] && $config === []) {
            return [];
        }

        $shipped = $this->activationValues->resolve($activation) + ActivationValues::fromConfig($config);
        $previous = $this->activationValues->previous($activation);
        $snapshot = $this->snapshot->get($code);
        $extraViews = $this->extraViewCodes($code, ViewOwnership::declaredCodes((array) $profile->get('store', [])));
        $writes = [];
        $viewSnapshots = [];
        foreach ($applied as $viewId => $paths) {
            if (!$this->viewExists($viewId)) {
                continue;
            }
            $viewCode = $extraViews[$viewId] ?? null;
            if ($viewCode !== null) {
                $viewShipped = $this->activationValues->resolveForView($activation, $viewCode)
                    + ActivationValues::fromConfigForView($config, $viewCode);
                $viewWrites = $this->reapplyView(
                    $code,
                    $viewId,
                    $paths,
                    $viewShipped,
                    $this->snapshot->get(ActivationValues::viewSnapshotKey($code, $viewCode)),
                    $this->activationValues->previousForView($activation, $viewCode)
                );
                $viewSnapshots[ActivationValues::viewSnapshotKey($code, $viewCode)] = $viewShipped;
                $writes += $viewWrites;
                continue;
            }
            $viewWrites = $this->reapplyView($code, $viewId, $paths, $shipped, $snapshot, $previous);
            $writes += $viewWrites;
        }
        $this->snapshot->save($code, $shipped);
        foreach ($viewSnapshots as $key => $values) {
            $this->snapshot->save($key, $values);
        }

        return $writes;
    }

    /**
     * @param string $code profile code
     * @param int $viewId
     * @param string[] $paths paths seeded at this view
     * @param array<string, string> $shipped
     * @param array<string, string> $snapshot
     * @param array<string, string[]> $previous
     * @return array<string, string> path => value written
     */
    private function reapplyView(
        string $code,
        int $viewId,
        array $paths,
        array $shipped,
        array $snapshot,
        array $previous
    ): array {
        $current = $this->currentValues($viewId, array_keys($shipped + $snapshot));
        $writes = ReapplyPlan::writes($shipped, $current, $snapshot, $previous, $paths);
        foreach ($writes as $path => $value) {
            $this->configWriter->save($path, $value, ScopeInterface::SCOPE_STORES, $viewId);
            $key = ScopeInterface::SCOPE_STORES . '/' . $viewId . '/' . $path;
            $this->tracker->record('reapply', $code, EntityTracker::TYPE_CONFIG, $key, $key);
        }
        foreach (ReapplyPlan::removals($shipped, $current, $snapshot) as $path) {
            $this->configWriter->delete($path, ScopeInterface::SCOPE_STORES, $viewId);
        }

        return $writes;
    }

    /**
     * Store view id => code of the extra views this profile created and still declares.
     *
     * @param string $code profile code
     * @param string[] $declared extra view codes in store.json
     * @return array<int, string>
     */
    private function extraViewCodes(string $code, array $declared): array
    {
        if ($declared === []) {
            return [];
        }
        $views = [];
        foreach ($this->tracker->entriesOfType($code, EntityTracker::TYPE_STORE_VIEW) as $entry) {
            if (in_array($entry['natural_key'], $declared, true)) {
                $views[(int) $entry['entity_id']] = $entry['natural_key'];
            }
        }

        return $views;
    }

    /**
     * Store view ids the profile's seed runs wrote config at, with the paths written there.
     *
     * @param string $code
     * @return array<int, string[]>
     */
    private function appliedPaths(string $code): array
    {
        $applied = [];
        foreach ($this->tracker->entriesOfType($code, EntityTracker::TYPE_CONFIG) as $entry) {
            if (preg_match('#^stores/(\d+)/(.+)$#', $entry['natural_key'], $m)) {
                $applied[(int) $m[1]][] = $m[2];
            }
        }

        return $applied;
    }

    /**
     * @param int $viewId
     * @return bool
     */
    private function viewExists(int $viewId): bool
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('store'), 'store_id')
            ->where('store_id = ?', $viewId);

        return (bool) $connection->fetchOne($select);
    }

    /**
     * @param int $viewId
     * @param string[] $paths
     * @return array<string, string>
     */
    private function currentValues(int $viewId, array $paths): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('core_config_data'), ['path', 'value'])
            ->where('scope = ?', ScopeInterface::SCOPE_STORES)
            ->where('scope_id = ?', $viewId)
            ->where('path IN (?)', $paths);

        return array_map('strval', $connection->fetchPairs($select));
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Siteation\Seed\Model\Activation\ActivationValues;
use Siteation\Seed\Model\Activation\AppliedSnapshot;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Last phase: presents the finished store. activation.json:
 *
 *   { "theme": "Nebula/Nft", "skin": "beauty", "config": { "nebula_nft/components/header_variant": "centered" } }
 *
 * Writes only at the profile's own store view, never wider, and tracks each row so clean removes it
 * even before the view itself goes. Extra views (store.json `views`) get the same values at their own
 * scope, overlaid with `views.<code>: {theme?, skin?, config?}`. Runs last so no earlier phase overrides the theme it sets.
 */
class ActivationGenerator implements GeneratorInterface
{
    public const SKIN_PATH = ActivationValues::SKIN_PATH;

    public function __construct(
        private readonly WriterInterface $configWriter,
        private readonly ActivationValues $activationValues,
        private readonly EntityTracker $tracker,
        private readonly StoreManagerInterface $storeManager,
        private readonly AppliedSnapshot $snapshot
    ) {
    }

    public function label(): string
    {
        return 'activation';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $activation = (array) $context->profile->get('activation', []);
        if ($activation === []) {
            $output->writeln('  <comment>No activation section; skipping.</comment>');
            return;
        }

        $store = $context->getStore();
        if ($store === null) {
            throw new \RuntimeException('activation needs the profile to create its own store view.');
        }

        $this->assertViewExists($store->storeViewId);

        $values = $this->activationValues->resolve($activation);
        foreach ($values as $path => $value) {
            $this->configWriter->save($path, $value, ScopeInterface::SCOPE_STORES, $store->storeViewId);
            $key = ScopeInterface::SCOPE_STORES . '/' . $store->storeViewId . '/' . $path;
            $this->tracker->record($context->runId, $context->profile->getCode(), EntityTracker::TYPE_CONFIG, $key, $key);
            $output->writeln(sprintf('  %s = %s', $path, $value));
        }
        $this->snapshot->merge($context->profile->getCode(), $values);

        foreach ($store->extraViews as $viewCode => $viewId) {
            $this->assertViewExists($viewId);
            $viewValues = $this->activationValues->resolveForView($activation, $viewCode);
            foreach ($viewValues as $path => $value) {
                $this->configWriter->save($path, $value, ScopeInterface::SCOPE_STORES, $viewId);
                $key = ScopeInterface::SCOPE_STORES . '/' . $viewId . '/' . $path;
                $this->tracker->record($context->runId, $context->profile->getCode(), EntityTracker::TYPE_CONFIG, $key, $key);
                $output->writeln(sprintf('  [%s] %s = %s', $viewCode, $path, $value));
            }
            $this->snapshot->merge(ActivationValues::viewSnapshotKey($context->profile->getCode(), $viewCode), $viewValues);
        }
    }

    /** Config written at a view id that is gone survives as orphan rows and breaks every later boot. */
    private function assertViewExists(int $viewId): void
    {
        $this->storeManager->reinitStores();
        try {
            $this->storeManager->getStore($viewId);
        } catch (NoSuchEntityException) {
            throw new \RuntimeException(sprintf(
                'Store view %d no longer exists; another seed run probably removed it. Nothing written.',
                $viewId
            ));
        }
    }
}

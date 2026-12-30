<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Generator;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Store\Model\ScopeInterface;
use Nebula\Seed\Model\Activation\ActivationValues;
use Nebula\Seed\Model\Run\RunContext;
use Nebula\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes the profile's URL suffixes before any category or product exists. Magento builds URL rewrites
 * with the suffix in force at save time, and a config writer save never rewrites them afterwards, so
 * the activation phase is too late for these two settings. It writes them again, with the same values.
 */
class UrlSuffixGenerator implements GeneratorInterface
{
    private const PATHS = [
        'catalog/seo/category_url_suffix',
        'catalog/seo/product_url_suffix',
    ];

    public function __construct(
        private readonly WriterInterface $configWriter,
        private readonly ActivationValues $activationValues,
        private readonly EntityTracker $tracker,
        private readonly ReinitableConfigInterface $reinitableConfig
    ) {
    }

    public function label(): string
    {
        return 'url-suffix';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $activation = (array) $context->profile->get('activation', []);
        $config = (array) $context->profile->get('config', []);
        $store = $context->getStore();

        if ($store === null) {
            // The config phase wrote these at default scope; later phases only need to see them.
            if ($this->suffixes(ActivationValues::fromConfig($config)) !== []) {
                $this->reinitableConfig->reinit();
            }
            return;
        }

        $shipped = (array) ($activation['config'] ?? []);
        $views = [
            $store->storeViewId => $this->activationValues->resolve(['config' => $shipped])
                + ActivationValues::fromConfig($config),
        ];
        foreach ($store->extraViews as $viewCode => $viewId) {
            $own = (array) ($activation['views'][$viewCode]['config'] ?? []);
            $views[$viewId] = $this->activationValues->resolve(['config' => $own + $shipped])
                + ActivationValues::fromConfigForView($config, $viewCode);
        }

        $written = false;
        foreach ($views as $viewId => $values) {
            foreach ($this->suffixes($values) as $path => $value) {
                $this->configWriter->save($path, $value, ScopeInterface::SCOPE_STORES, $viewId);
                $key = ScopeInterface::SCOPE_STORES . '/' . $viewId . '/' . $path;
                $this->tracker->record($context->runId, $context->profile->getCode(), EntityTracker::TYPE_CONFIG, $key, $key);
                $output->writeln(sprintf('  %s = "%s" at store view %d', $path, $value, $viewId));
                $written = true;
            }
        }

        if ($written) {
            $this->reinitableConfig->reinit();
        }
    }

    /**
     * @param array<string, string> $values config path => value
     * @return array<string, string> the URL suffix rows among them
     */
    private function suffixes(array $values): array
    {
        return array_intersect_key($values, array_flip(self::PATHS));
    }
}

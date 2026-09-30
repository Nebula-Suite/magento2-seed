<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Model\ScopeInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Last phase: presents the finished store. activation.json:
 *
 *   { "theme": "Nebula/Nft", "skin": "beauty", "config": { "nebula_nft/components/header_variant": "centered" } }
 *
 * Writes only at the profile's own store view, never wider, and tracks each row so clean removes it
 * even before the view itself goes. Runs last so no earlier phase overrides the theme it sets.
 */
class ActivationGenerator implements GeneratorInterface
{
    public const SKIN_PATH = 'nebula_nft/skin/active';
    private const THEME_PATH = 'design/theme/theme_id';

    public function __construct(
        private readonly WriterInterface $configWriter,
        private readonly ThemeProviderInterface $themeProvider,
        private readonly EntityTracker $tracker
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

        $values = [];
        $themeCode = (string) ($activation['theme'] ?? '');
        if ($themeCode !== '') {
            $theme = $this->themeProvider->getThemeByFullPath('frontend/' . $themeCode);
            if (!$theme || !$theme->getId()) {
                throw new \RuntimeException(sprintf('Theme "%s" is not registered; is its package installed?', $themeCode));
            }
            $values[self::THEME_PATH] = (string) $theme->getId();
        }
        if (($activation['skin'] ?? '') !== '') {
            $values[self::SKIN_PATH] = (string) $activation['skin'];
        }
        foreach ((array) ($activation['config'] ?? []) as $path => $value) {
            $values[(string) $path] = is_bool($value) ? (string) (int) $value : (string) $value;
        }

        foreach ($values as $path => $value) {
            $this->configWriter->save($path, $value, ScopeInterface::SCOPE_STORES, $store->storeViewId);
            $key = ScopeInterface::SCOPE_STORES . '/' . $store->storeViewId . '/' . $path;
            $this->tracker->record($context->runId, $context->profile->getCode(), EntityTracker::TYPE_CONFIG, $key, $key);
            $output->writeln(sprintf('  %s = %s', $path, $value));
        }
    }
}

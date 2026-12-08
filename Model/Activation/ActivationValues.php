<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Activation;

use Magento\Framework\View\Design\Theme\ThemeProviderInterface;

/**
 * Turns an activation section into the config rows it ships: theme id, skin and every config path,
 * all as strings the way core_config_data stores them.
 */
class ActivationValues
{
    public const SKIN_PATH = 'nebula_storefront/skin/active';
    public const THEME_PATH = 'design/theme/theme_id';

    public function __construct(private readonly ThemeProviderInterface $themeProvider)
    {
    }

    /**
     * @param array<string, mixed> $activation
     * @return array<string, string> config path => value
     */
    public function resolve(array $activation): array
    {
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
            $values[(string) $path] = self::normalise($value);
        }

        return $values;
    }

    /**
     * The store-scope rows config.json ships: `values` plus the default and allowed currency.
     * The base currency is website-scope and written at default scope, so it is not tracked.
     *
     * @param array<string, mixed> $config
     * @return array<string, string> config path => value
     */
    public static function fromConfig(array $config): array
    {
        $values = [];
        foreach ((array) ($config['values'] ?? []) as $path => $value) {
            $values[(string) $path] = self::normalise($value);
        }
        $currency = (array) ($config['currency'] ?? []);
        if (isset($currency['default'])) {
            $values['currency/options/default'] = self::normalise($currency['default']);
        }
        if ((array) ($currency['allow'] ?? []) !== []) {
            $values['currency/options/allow'] = self::normalise($currency['allow']);
        }

        return $values;
    }

    /**
     * What an extra view ships: the profile's own activation values, overlaid with its
     * `views.<code>` block (theme, skin, config). Store scope inherits from the website, not from
     * the default view, so the extra view needs the primary values written at its own scope too.
     *
     * @param array<string, mixed> $activation
     * @param string $viewCode
     * @return array<string, string> config path => value
     */
    public function resolveForView(array $activation, string $viewCode): array
    {
        $block = (array) (((array) ($activation['views'] ?? []))[$viewCode] ?? []);

        return $this->resolve($block) + $this->resolve($activation);
    }

    /**
     * What config.json ships at an extra view: the profile's own rows, overlaid with the flat
     * `views.<code>` path map.
     *
     * @param array<string, mixed> $config
     * @param string $viewCode
     * @return array<string, string> config path => value
     */
    public static function fromConfigForView(array $config, string $viewCode): array
    {
        $values = [];
        foreach ((array) (((array) ($config['views'] ?? []))[$viewCode] ?? []) as $path => $value) {
            $values[(string) $path] = self::normalise($value);
        }

        return $values + self::fromConfig($config);
    }

    /**
     * Earlier shipped defaults at an extra view: its own `views.<code>.previous` over the profile's.
     *
     * @param array<string, mixed> $activation
     * @param string $viewCode
     * @return array<string, string[]>
     */
    public function previousForView(array $activation, string $viewCode): array
    {
        $block = (array) (((array) ($activation['views'] ?? []))[$viewCode] ?? []);

        return $this->previous($block) + $this->previous($activation);
    }

    /**
     * Snapshot key of an extra view, so its shipped values are compared apart from the primary view's.
     *
     * @param string $profile
     * @param string $viewCode
     * @return string
     */
    public static function viewSnapshotKey(string $profile, string $viewCode): string
    {
        return $profile . '@' . $viewCode;
    }

    /**
     * Earlier shipped defaults per path, from the optional `previous` map: `{ "path": ["24"] }`.
     *
     * @param array<string, mixed> $activation
     * @return array<string, string[]>
     */
    public function previous(array $activation): array
    {
        $previous = [];
        foreach ((array) ($activation['previous'] ?? []) as $path => $values) {
            $previous[(string) $path] = array_map(self::normalise(...), (array) $values);
        }

        return $previous;
    }

    private static function normalise(mixed $value): string
    {
        if (is_array($value)) {
            return implode(',', $value);
        }

        return is_bool($value) ? (string) (int) $value : (string) $value;
    }
}

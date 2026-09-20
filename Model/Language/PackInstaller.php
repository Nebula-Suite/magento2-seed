<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Language;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader as ModuleDirReader;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Installs the Magento UI translation pack for a locale via Composer, from the vetted map in
 * etc/language-packs.json. Magento ships no language packs of its own, so a store view with a
 * nl_NL locale renders English chrome until its pack is installed; this closes that gap as part
 * of generation instead of leaving it as a manual step.
 *
 * Composer packages are deliberately NOT tracked for teardown: removing a language pack on clean
 * could break other store views that started using the locale, and an extra installed pack is
 * harmless. seed:clean leaves them in place.
 */
class PackInstaller
{
    private const MAP_FILE = 'language-packs.json';

    /** @var array<string, string>|null */
    private ?array $map = null;

    public function __construct(
        private readonly ModuleDirReader $moduleDirReader,
        private readonly TypeListInterface $cacheTypeList
    ) {
    }

    /**
     * @param string[] $locales
     * @return int|null number of packs installed, or null when Composer failed
     */
    public function ensure(array $locales, OutputInterface $output): ?int
    {
        $wanted = [];
        foreach (array_unique(array_filter($locales)) as $locale) {
            if ($locale === 'en_US') {
                continue; // Magento's source language needs no pack
            }
            $package = $this->map()[$locale] ?? null;
            if ($package === null) {
                $output->writeln(sprintf(
                    '  <comment>No language pack mapped for %s; the UI stays English for that view.</comment>',
                    $locale
                ));
                continue;
            }
            if (!is_dir(BP . '/vendor/' . $package)) {
                $wanted[$locale] = $package;
            }
        }

        if ($wanted === []) {
            return 0;
        }

        $composer = getenv('SEED_COMPOSER') ?: 'composer';
        $command = sprintf(
            'cd %s && %s require %s --no-interaction 2>&1',
            escapeshellarg(BP),
            escapeshellcmd($composer),
            implode(' ', array_map('escapeshellarg', array_values($wanted)))
        );

        $output->writeln(sprintf('  Installing language pack(s): %s', implode(', ', array_values($wanted))));

        $lines = [];
        $exitCode = 1;
        exec($command, $lines, $exitCode);

        if ($exitCode !== 0) {
            $output->writeln('  <error>Composer failed; install the pack(s) by hand:</error>');
            $output->writeln('    composer require ' . implode(' ', array_values($wanted)));
            foreach (array_slice($lines, -5) as $line) {
                $output->writeln('    ' . $line);
            }
            return null;
        }

        // New dictionaries only reach the storefront once the translation caches let go.
        foreach (['translate', 'block_html', 'full_page'] as $type) {
            $this->cacheTypeList->cleanType($type);
        }

        return count($wanted);
    }

    /** @return array<string, string> locale => composer package */
    private function map(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }

        $path = $this->moduleDirReader->getModuleDir(Dir::MODULE_ETC_DIR, 'Siteation_Seed') . '/' . self::MAP_FILE;
        $decoded = json_decode((string) file_get_contents($path), true, 4, JSON_THROW_ON_ERROR);

        return $this->map = (array) ($decoded['packs'] ?? []);
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Siteation\Seed\Model\Language\PackInstaller;
use Siteation\Seed\Model\Run\RunContext;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Installs the UI translation pack for every locale the profile's store views use, right after the
 * store phase created those views. Opt out per profile with `"language_packs": false` in store.json.
 */
class LanguagePackGenerator implements GeneratorInterface
{
    public function __construct(private readonly PackInstaller $installer)
    {
    }

    public function label(): string
    {
        return 'language-packs';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $store = (array) $context->profile->get('store', []);
        if ($store === [] || ($store['language_packs'] ?? true) === false) {
            $output->writeln('  <comment>Language packs skipped.</comment>');
            return;
        }

        $locales = array_values($context->getStore()?->viewLocales ?? []);
        if ($locales === []) {
            $locales = [(string) ($store['locale'] ?? '')];
        }

        $installed = $this->installer->ensure($locales, $output);
        if ($installed === null) {
            $output->writeln('  <error>Language packs incomplete; some views keep English chrome until installed.</error>');
            return;
        }
        $output->writeln($installed > 0
            ? sprintf('  <info>%d language pack(s) installed.</info>', $installed)
            : '  All required language packs already present.');
    }
}

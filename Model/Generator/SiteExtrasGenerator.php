<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Integration\Api\IntegrationServiceInterface;
use Magento\Sitemap\Model\ResourceModel\Sitemap as SitemapResource;
use Magento\Sitemap\Model\SitemapFactory;
use Magento\Variable\Model\ResourceModel\Variable as VariableResource;
use Magento\Variable\Model\VariableFactory;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Small one-row grids from extras: a sitemap entry for the profile's primary store (the row only;
 * the XML file is generated from the admin or by cron), custom variables, and inactive API
 * integrations. All tracked.
 */
class SiteExtrasGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly SitemapFactory $sitemapFactory,
        private readonly SitemapResource $sitemapResource,
        private readonly VariableFactory $variableFactory,
        private readonly VariableResource $variableResource,
        private readonly IntegrationServiceInterface $integrationService,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'site-extras';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $extras = (array) $context->profile->get('extras', []);
        $sitemapConfig = (array) ($extras['sitemap'] ?? []);
        $variables = (array) ($extras['variables'] ?? []);
        $integrations = (array) ($extras['integrations'] ?? []);

        if ($sitemapConfig === [] && $variables === [] && $integrations === []) {
            $output->writeln('  <comment>No sitemap, variable or integration config; skipping.</comment>');
            return;
        }

        $sitemaps = $sitemapConfig !== [] ? ($this->ensureSitemap($context, $sitemapConfig) ? 1 : 0) : 0;

        $created = 0;
        foreach ($variables as $variableData) {
            $created += $this->ensureVariable($context, (array) $variableData) ? 1 : 0;
        }

        $createdIntegrations = 0;
        foreach ($integrations as $integrationData) {
            $createdIntegrations += $this->ensureIntegration($context, (array) $integrationData) ? 1 : 0;
        }

        $output->writeln(sprintf(
            '  <info>%d sitemap(s), %d custom variable(s), %d integration(s).</info>',
            $sitemaps,
            $created,
            $createdIntegrations
        ));
    }

    /** @param array<string, mixed> $data */
    private function ensureIntegration(RunContext $context, array $data): bool
    {
        $name = (string) ($data['name'] ?? '');
        if ($name === '') {
            return false;
        }
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_INTEGRATION, $name) !== null) {
            return false;
        }

        $integration = $this->integrationService->create([
            'name' => $name,
            'email' => (string) ($data['email'] ?? 'qa-integration@example.com'),
            'endpoint' => (string) ($data['endpoint'] ?? 'https://example.com/qa-endpoint'),
            'all_resources' => false,
            'resource' => (array) ($data['resources'] ?? ['Magento_Catalog::catalog']),
        ]);

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_INTEGRATION,
            (string) $integration->getId(),
            $name
        );

        return true;
    }

    /** @param array<string, mixed> $config */
    private function ensureSitemap(RunContext $context, array $config): bool
    {
        $filename = (string) ($config['filename'] ?? 'sitemap_seed.xml');
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_SITEMAP, $filename) !== null) {
            return false;
        }

        $sitemap = $this->sitemapFactory->create();
        $sitemap->setSitemapFilename($filename)
            ->setSitemapPath((string) ($config['path'] ?? '/'))
            ->setStoreId($context->getStore()?->storeViewId ?? 1);
        $this->sitemapResource->save($sitemap);

        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_SITEMAP, (string) $sitemap->getId(), $filename);

        return true;
    }

    /** @param array<string, mixed> $data */
    private function ensureVariable(RunContext $context, array $data): bool
    {
        $code = (string) ($data['code'] ?? '');
        if ($code === '') {
            return false;
        }
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_VARIABLE, $code) !== null) {
            return false;
        }

        $variable = $this->variableFactory->create();
        $variable->setCode($code)
            ->setName((string) ($data['name'] ?? $code))
            ->setHtmlValue((string) ($data['html'] ?? ''))
            ->setPlainValue((string) ($data['plain'] ?? ''));
        $this->variableResource->save($variable);

        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_VARIABLE, (string) $variable->getId(), $code);

        return true;
    }
}

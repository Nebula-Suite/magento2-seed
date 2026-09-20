<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Email\Model\ResourceModel\Template as TemplateResource;
use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Store\Model\ScopeInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Email template overrides from extras.email_templates: one custom template per transactional,
 * visibly marked as seeded, and assigned in configuration at the primary view's scope, so the
 * Email Templates grid has rows and per-view template assignment is testable. Templates are
 * tracked; the config rows die with the store view on teardown.
 */
class EmailTemplateGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly TemplateFactory $templateFactory,
        private readonly TemplateResource $templateResource,
        private readonly WriterInterface $configWriter,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'email-templates';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $templates = (array) ($context->profile->get('extras', [])['email_templates'] ?? []);
        if ($templates === []) {
            $output->writeln('  <comment>No email template config; skipping.</comment>');
            return;
        }

        $viewId = $context->getStore()?->storeViewId;
        $created = 0;
        foreach ($templates as $templateData) {
            $created += $this->ensureTemplate($context, (array) $templateData, $viewId) ? 1 : 0;
        }

        $output->writeln(sprintf(
            '  <info>%d email template override(s)%s.</info>',
            $created,
            $viewId !== null ? ' assigned to view ' . $viewId : ''
        ));
    }

    /** @param array<string, mixed> $data */
    private function ensureTemplate(RunContext $context, array $data, ?int $viewId): bool
    {
        $label = (string) ($data['label'] ?? '');
        if ($label === '') {
            return false;
        }
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_EMAIL_TEMPLATE, $label) !== null) {
            return false;
        }

        $template = $this->templateFactory->create();
        $template->setTemplateCode($label)
            ->setTemplateSubject((string) ($data['subject'] ?? $label))
            ->setTemplateText(
                '{{template config_path="design/email/header_template"}}'
                . '<h1>' . $label . '</h1>'
                . '<p>Seeded override so per-view template assignment is visible and testable. '
                . 'Profile ' . $profileCode . '.</p>'
                . '{{template config_path="design/email/footer_template"}}'
            )
            ->setTemplateType(2)
            ->setOrigTemplateCode((string) ($data['orig'] ?? ''));
        $this->templateResource->save($template);

        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_EMAIL_TEMPLATE, (string) $template->getId(), $label);

        if ($viewId !== null && ($path = (string) ($data['config_path'] ?? '')) !== '') {
            $this->configWriter->save($path, (string) $template->getId(), ScopeInterface::SCOPE_STORES, $viewId);
        }

        return true;
    }
}

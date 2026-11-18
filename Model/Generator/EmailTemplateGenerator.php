<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Email\Model\ResourceModel\Template as TemplateResource;
use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Store\Model\ScopeInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\ContentHash;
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
        $subject = (string) ($data['subject'] ?? $label);
        $text = '{{template config_path="design/email/header_template"}}'
            . '<h1>' . $label . '</h1>'
            . '<p>Seeded override so per-view template assignment is visible and testable. '
            . 'Profile ' . $profileCode . '.</p>'
            . '{{template config_path="design/email/footer_template"}}';
        $shipped = ContentHash::of(['subject' => $subject, 'text' => $text]);

        $trackedId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_EMAIL_TEMPLATE, $label);
        if ($trackedId !== null) {
            $this->refresh($profileCode, $label, $trackedId, $subject, $text, $shipped);
            return false;
        }

        $template = $this->templateFactory->create();
        $template->setTemplateCode($label)
            ->setTemplateSubject($subject)
            ->setTemplateText($text)
            ->setTemplateType(2)
            ->setOrigTemplateCode((string) ($data['orig'] ?? ''));
        $this->templateResource->save($template);

        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_EMAIL_TEMPLATE, (string) $template->getId(), $label);
        $this->tracker->saveContentHash($profileCode, EntityTracker::TYPE_EMAIL_TEMPLATE, $label, $shipped);

        if ($viewId !== null && ($path = (string) ($data['config_path'] ?? '')) !== '') {
            $this->configWriter->save($path, (string) $template->getId(), ScopeInterface::SCOPE_STORES, $viewId);
        }

        return true;
    }

    /**
     * Brings a tracked template up to the profile unless an admin edited it since the seed wrote it.
     */
    private function refresh(string $profileCode, string $label, string $id, string $subject, string $text, string $shipped): void
    {
        $template = $this->templateFactory->create();
        $this->templateResource->load($template, $id);
        if (!$template->getId()) {
            return;
        }

        $current = ContentHash::of([
            'subject' => (string) $template->getData('template_subject'),
            'text' => (string) $template->getData('template_text'),
        ]);
        $stored = $this->tracker->contentHash($profileCode, EntityTracker::TYPE_EMAIL_TEMPLATE, $label);
        $decision = ContentHash::decide($stored, $current, $shipped);
        if ($decision === ContentHash::UPDATE) {
            $template->setData('template_subject', $subject)->setData('template_text', $text);
            $this->templateResource->save($template);
        }
        if ($decision === ContentHash::UPDATE || $decision === ContentHash::ADOPT) {
            $this->tracker->saveContentHash($profileCode, EntityTracker::TYPE_EMAIL_TEMPLATE, $label, $shipped);
        }
    }
}

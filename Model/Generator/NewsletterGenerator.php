<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Newsletter\Model\Queue;
use Magento\Newsletter\Model\QueueFactory;
use Magento\Newsletter\Model\ResourceModel\Queue as QueueResource;
use Magento\Newsletter\Model\ResourceModel\Subscriber as SubscriberResource;
use Magento\Newsletter\Model\ResourceModel\Template as TemplateResource;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;
use Magento\Newsletter\Model\TemplateFactory;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\ContentHash;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Siteation\Seed\Model\Tracking\RowRelocator;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Newsletter data from extras.newsletter: subscribers (a share of the profile's customers plus
 * guest emails, mixed statuses, spread across the store views), one template, and one sent queue.
 * All tracked; guest subscribers have no owning entity to cascade from.
 */
class NewsletterGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly SubscriberFactory $subscriberFactory,
        private readonly SubscriberResource $subscriberResource,
        private readonly TemplateFactory $templateFactory,
        private readonly TemplateResource $templateResource,
        private readonly QueueFactory $queueFactory,
        private readonly QueueResource $queueResource,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker,
        private readonly RowRelocator $relocator
    ) {
    }

    public function label(): string
    {
        return 'newsletter';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['newsletter'] ?? []);
        if ($config === []) {
            $output->writeln('  <comment>No newsletter config; skipping.</comment>');
            return;
        }

        $store = $context->getStore();
        $viewIds = $store !== null ? array_keys($store->viewLocales) : [1];
        $primaryView = $store?->storeViewId ?? 1;

        $subscribers = $this->subscribeCustomers($context, $config, $primaryView);
        $subscribers += $this->subscribeGuests($context, $config, $viewIds);
        $templateId = $this->ensureTemplate($context, $config);
        $queues = $templateId !== null ? ($this->ensureQueue($context, $templateId, $viewIds) ? 1 : 0) : 0;

        $output->writeln(sprintf(
            '  <info>%d subscriber(s), %d queue(s).</info>',
            $subscribers,
            $queues
        ));
    }

    /** @param array<string, mixed> $config */
    private function subscribeCustomers(RunContext $context, array $config, int $storeId): int
    {
        $share = (float) ($config['customer_share'] ?? 0.5);
        if ($share <= 0) {
            return 0;
        }

        // Status mix: mostly subscribed, every fifth unsubscribed so both filters have data.
        $every = max(1, (int) round(1 / $share));
        $created = 0;
        foreach ($this->tracker->entriesOfType($context->profile->getCode(), EntityTracker::TYPE_CUSTOMER) as $i => $entry) {
            if ($i % $every !== 0) {
                continue;
            }
            try {
                $customer = $this->customerRepository->getById((int) $entry['entity_id']);
            } catch (\Throwable) {
                continue;
            }
            $status = ($created % 5 === 4) ? Subscriber::STATUS_UNSUBSCRIBED : Subscriber::STATUS_SUBSCRIBED;
            $created += $this->ensureSubscriber(
                $context,
                (string) $customer->getEmail(),
                (int) ($customer->getStoreId() ?: $storeId),
                $status,
                (int) $customer->getId()
            ) ? 1 : 0;
        }

        return $created;
    }

    /** @param int[] $viewIds */
    private function subscribeGuests(RunContext $context, array $config, array $viewIds): int
    {
        $guests = (int) ($config['guests'] ?? 0);
        $created = 0;
        for ($i = 1; $i <= $guests; $i++) {
            $status = $i === $guests
                ? Subscriber::STATUS_UNCONFIRMED
                : Subscriber::STATUS_SUBSCRIBED;
            $created += $this->ensureSubscriber(
                $context,
                sprintf('qa-news-%d@example.com', $i),
                $viewIds[$i % count($viewIds)],
                $status,
                null
            ) ? 1 : 0;
        }

        return $created;
    }

    private function ensureSubscriber(RunContext $context, string $email, int $storeId, int $status, ?int $customerId): bool
    {
        $connection = $this->resource->getConnection();
        $exists = (bool) $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('newsletter_subscriber'), 'subscriber_id')
                ->where('subscriber_email = ?', $email)
                ->where('store_id = ?', $storeId)
        );
        if ($exists) {
            return false;
        }
        $moved = $this->relocator->move(
            $context->profile->getCode(),
            EntityTracker::TYPE_NEWSLETTER_SUBSCRIBER,
            $email,
            $storeId,
            'newsletter_subscriber',
            'subscriber_id'
        );
        if ($moved) {
            return false;
        }

        $subscriber = $this->subscriberFactory->create();
        $subscriber->setStoreId($storeId)
            ->setEmail($email)
            ->setSubscriberEmail($email)
            ->setSubscriberStatus($status)
            ->setSubscriberConfirmCode(substr(hash('sha256', 'qa-' . $email), 0, 32));
        if ($customerId !== null) {
            $subscriber->setCustomerId($customerId);
        }
        $this->subscriberResource->save($subscriber);

        $this->tracker->record(
            $context->runId,
            $context->profile->getCode(),
            EntityTracker::TYPE_NEWSLETTER_SUBSCRIBER,
            (string) $subscriber->getId(),
            $email . ':' . $storeId
        );

        return true;
    }

    /** @param array<string, mixed> $config */
    private function ensureTemplate(RunContext $context, array $config): ?int
    {
        $code = (string) ($config['template_code'] ?? 'qa-newsletter');
        $profileCode = $context->profile->getCode();
        $subject = (string) ($config['template_subject'] ?? 'News from the QA store');
        $text = '<p>Sample newsletter issue, generated by seed:generate. {{var subscriber.getUnsubscriptionLink()}}</p>';
        $shipped = ContentHash::of(['subject' => $subject, 'text' => $text]);

        $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_NEWSLETTER_TEMPLATE, $code);
        if ($existing !== null) {
            $this->refreshTemplate($profileCode, $code, $existing, $subject, $text, $shipped);

            return (int) $existing;
        }

        $template = $this->templateFactory->create();
        $template->setTemplateCode($code)
            ->setTemplateSubject($subject)
            ->setTemplateText($text)
            ->setTemplateType(2)
            ->setTemplateSenderName('Nebula QA')
            ->setTemplateSenderEmail('qa-news@example.com')
            ->setTemplateActual(1);
        $this->templateResource->save($template);

        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_NEWSLETTER_TEMPLATE, (string) $template->getId(), $code);
        $this->tracker->saveContentHash($profileCode, EntityTracker::TYPE_NEWSLETTER_TEMPLATE, $code, $shipped);

        return (int) $template->getId();
    }

    /**
     * Brings a tracked template up to the profile unless an admin edited it since the seed wrote it.
     */
    private function refreshTemplate(string $profileCode, string $code, string $id, string $subject, string $text, string $shipped): void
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
        $stored = $this->tracker->contentHash($profileCode, EntityTracker::TYPE_NEWSLETTER_TEMPLATE, $code);
        $decision = ContentHash::decide($stored, $current, $shipped);
        if ($decision === ContentHash::UPDATE) {
            $template->setData('template_subject', $subject)->setData('template_text', $text);
            $this->templateResource->save($template);
        }
        if ($decision === ContentHash::UPDATE || $decision === ContentHash::ADOPT) {
            $this->tracker->saveContentHash($profileCode, EntityTracker::TYPE_NEWSLETTER_TEMPLATE, $code, $shipped);
        }
    }

    /** @param int[] $viewIds */
    private function ensureQueue(RunContext $context, int $templateId, array $viewIds): bool
    {
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_NEWSLETTER_QUEUE, 'qa-queue-1') !== null) {
            return false;
        }

        $queue = $this->queueFactory->create();
        $queue->setTemplateId($templateId)
            ->setNewsletterSubject('News from the QA store')
            ->setNewsletterSenderName('Nebula QA')
            ->setNewsletterSenderEmail('qa-news@example.com')
            ->setNewsletterText('<p>Sample newsletter issue, generated by seed:generate.</p>')
            ->setQueueStatus(Queue::STATUS_SENT)
            ->setQueueStartAt($context->referenceDate . ' 09:00:00')
            ->setQueueFinishAt($context->referenceDate . ' 09:05:00')
            ->setStores($viewIds);
        $this->queueResource->save($queue);

        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_NEWSLETTER_QUEUE, (string) $queue->getId(), 'qa-queue-1');

        return true;
    }
}

<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Framework\App\ResourceConnection;
use Magento\GiftMessage\Model\MessageFactory;
use Magento\GiftMessage\Model\ResourceModel\Message as MessageResource;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface as TransactionBuilder;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Decorates the order phase's output with the sales-side extras real shops accumulate: a capture
 * payment transaction on every invoiced order, and gift messages on a share of orders. Transactions
 * die with their order (FK cascade); gift messages do not, so those are tracked.
 */
class SalesExtrasGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly TransactionBuilder $transactionBuilder,
        private readonly TransactionRepositoryInterface $transactionRepository,
        private readonly MessageFactory $messageFactory,
        private readonly MessageResource $messageResource,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'sales-extras';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['sales_extras'] ?? []);
        if ($config === []) {
            $output->writeln('  <comment>No sales extras config; skipping.</comment>');
            return;
        }

        $orders = $this->tracker->entriesOfType($context->profile->getCode(), EntityTracker::TYPE_ORDER);
        if ($orders === []) {
            $output->writeln('  <comment>No tracked orders to decorate.</comment>');
            return;
        }

        $transactions = 0;
        $giftMessages = 0;
        $giftShare = (float) ($config['gift_message_share'] ?? 0.0);
        $withTransactions = (bool) ($config['transactions'] ?? false);
        $giftEvery = $giftShare > 0 ? max(1, (int) round(1 / $giftShare)) : 0;

        foreach ($orders as $i => $entry) {
            try {
                $order = $this->orderRepository->get((int) $entry['entity_id']);
            } catch (\Throwable) {
                continue;
            }

            if ($withTransactions && (float) $order->getTotalInvoiced() > 0) {
                $transactions += $this->ensureCaptureTransaction($order) ? 1 : 0;
            }

            if ($giftEvery > 0 && $i % $giftEvery === 0) {
                $giftMessages += $this->ensureGiftMessage($context, $order) ? 1 : 0;
            }
        }

        $output->writeln(sprintf(
            '  <info>%d payment transaction(s), %d gift message(s).</info>',
            $transactions,
            $giftMessages
        ));
    }

    private function ensureCaptureTransaction(\Magento\Sales\Api\Data\OrderInterface $order): bool
    {
        $payment = $order->getPayment();
        if ($payment === null) {
            return false;
        }

        $txnId = 'qa-' . $order->getIncrementId() . '-capture';
        $connection = $this->resource->getConnection();
        $exists = (bool) $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('sales_payment_transaction'), 'transaction_id')
                ->where('txn_id = ?', $txnId)
        );
        if ($exists) {
            return false;
        }

        $transaction = $this->transactionBuilder
            ->setPayment($payment)
            ->setOrder($order)
            ->setTransactionId($txnId)
            ->setFailSafe(true)
            ->build(TransactionInterface::TYPE_CAPTURE);
        $transaction->setIsClosed(1);
        $this->transactionRepository->save($transaction);

        return true;
    }

    private function ensureGiftMessage(RunContext $context, \Magento\Sales\Api\Data\OrderInterface $order): bool
    {
        if ((int) $order->getGiftMessageId() > 0) {
            return false;
        }

        $notes = [
            'Happy birthday! Enjoy this one.',
            'A small thank you for everything.',
            'Congratulations on the new home.',
            'Just because. Enjoy!',
        ];
        $random = $context->sub('gift:' . $order->getIncrementId());

        $message = $this->messageFactory->create();
        $message->setSender((string) $order->getCustomerName())
            ->setRecipient((string) $order->getCustomerFirstname())
            ->setMessage($random->pick($notes));
        $this->messageResource->save($message);

        $this->tracker->record(
            $context->runId,
            $context->profile->getCode(),
            EntityTracker::TYPE_GIFT_MESSAGE,
            (string) $message->getId(),
            'order-' . $order->getIncrementId()
        );

        $connection = $this->resource->getConnection();
        $connection->update(
            $this->resource->getTableName('sales_order'),
            ['gift_message_id' => (int) $message->getId()],
            ['entity_id = ?' => (int) $order->getEntityId()]
        );

        return true;
    }
}

<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment\Ipn;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\Exception\IllegalTransitionException;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Turmite\Payment;
use Turmite\PaymentStatus;
use Turmite\ShopwarePayment\Amount;
use Turmite\ShopwarePayment\Checkout\PaymentHandler;
use Turmite\ShopwarePayment\Installer\OrderFields;

/**
 * Applies a payment update to its order transaction.
 */
class TransactionUpdater
{
    public const PAYMENT_ID = 'turmite_payment_id';
    public const UPDATED = 'turmite_updated';
    public const EVENTS = 'turmite_events';

    private const MAX_EVENTS = 50;
    private const FINAL = [PaymentStatus::FINISHED, PaymentStatus::REFUNDED, PaymentStatus::EXPIRED, PaymentStatus::FAILED];
    private const PAID = [
        OrderTransactionStates::STATE_PAID,
        OrderTransactionStates::STATE_REFUNDED,
        OrderTransactionStates::STATE_PARTIALLY_REFUNDED,
        OrderTransactionStates::STATE_CHARGEBACK,
    ];

    /**
     * @param EntityRepository<OrderTransactionCollection> $transactions
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $transactions,
        private readonly EntityRepository $orders,
        private readonly StateMachineRegistry $stateMachine,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function salesChannelId(string $transactionId): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(o.sales_channel_id)) FROM order_transaction t
             INNER JOIN `order` o ON o.id = t.order_id AND o.version_id = t.order_version_id
             WHERE t.id = :id AND t.version_id = :version',
            ['id' => Uuid::fromHexToBytes($transactionId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );

        return \is_string($id) ? $id : null;
    }

    /**
     * Updates the transaction while it holds a lock on its row, so two updates cannot apply twice.
     *
     * @return bool False when the payment belongs to another order.
     */
    public function update(string $transactionId, Payment $payment): bool
    {
        return RetryableTransaction::retryable($this->connection, function () use ($transactionId, $payment): bool {
            $this->connection->fetchOne(
                'SELECT id FROM order_transaction WHERE id = :id AND version_id = :version FOR UPDATE',
                ['id' => Uuid::fromHexToBytes($transactionId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            );
            $context = new Context(new SystemSource());
            $criteria = (new Criteria([$transactionId]))
                ->addAssociation('order.currency')
                ->addAssociation('order.transactions.stateMachineState')
                ->addAssociation('stateMachineState');
            $transaction = $this->transactions->search($criteria, $context)->getEntities()->first();
            $order = $transaction?->getOrder();
            if ($transaction === null || $order === null || $order->getOrderNumber() !== $payment->orderId) {
                return false;
            }
            $this->apply($transaction, $order, $payment, $context);

            return true;
        });
    }

    private function apply(OrderTransactionEntity $transaction, OrderEntity $order, Payment $payment, Context $context): void
    {
        // Each deposit after `finished` comes again as `finished` with a larger amount.
        $event = $payment->paymentId . ':' . $payment->paymentStatus . ($payment->isPaid() ? ':' . $payment->actuallyPaid : '');
        $events = $transaction->getCustomFieldsValue(self::EVENTS);
        $events = \is_array($events) ? array_values($events) : [];
        if (\in_array($event, $events, true)) {
            return;
        }
        $changes = [self::EVENTS => \array_slice([...$events, $event], -self::MAX_EVENTS)];
        $latest = $transaction->getCustomFieldsValue(self::PAYMENT_ID);
        $latest = \is_string($latest) ? $latest : '';
        $updated = $payment->updatedAt->format('Y-m-d H:i:s.v');
        $isOld = $this->compareIds($payment->paymentId, $latest) < 0
            || ($payment->paymentId === $latest && $updated < $transaction->getCustomFieldsValue(self::UPDATED));
        $isPaid = \in_array($transaction->getStateMachineState()?->getTechnicalName(), self::PAID, true);

        $mismatch = $this->mismatch($transaction, $order, $payment);
        if ($mismatch !== []) {
            $this->show($order, [OrderFields::NOTE => \sprintf(
                'Payment %s (%s) does not agree with the order: %s. Examine it in the Turmite dashboard.',
                $payment->paymentId,
                $payment->paymentStatus,
                implode(', ', $mismatch),
            )], $context);
            $action = $isPaid ? null : StateMachineTransitionActions::ACTION_PROCESS_UNCONFIRMED;
        } elseif ($isPaid && $payment->paymentId !== $latest) {
            if ($payment->isPaid()) {
                $this->show($order, [OrderFields::NOTE => \sprintf('Payment %s also finished. Examine it for a double payment.', $payment->paymentId)], $context);
            }
            $action = null;
        } elseif ($isOld && !$payment->isPaid()) {
            $action = null;
        } else {
            $changes += [
                self::PAYMENT_ID => $payment->paymentId,
                self::UPDATED => $updated,
                PaymentHandler::PENDING => !$isPaid && !\in_array($payment->paymentStatus, self::FINAL, true),
            ];
            $this->show($order, $this->details($order, $transaction, $payment), $context);
            $action = $this->action($payment, $isPaid);
        }

        $this->transactions->update([['id' => $transaction->getId(), 'customFields' => $changes]], $context);
        if ($action !== null) {
            $this->transition($transaction->getId(), $action, $context);
        }
        $this->logger->info('IPN applied.', ['order' => $order->getOrderNumber(), 'event' => $event, 'action' => $action]);
    }

    private function action(Payment $payment, bool $isPaid): ?string
    {
        if ($payment->paymentStatus === PaymentStatus::REFUNDED) {
            return StateMachineTransitionActions::ACTION_REFUND;
        }
        if ($isPaid) {
            return null;
        }

        return match ($payment->paymentStatus) {
            PaymentStatus::FINISHED => StateMachineTransitionActions::ACTION_PAID,
            PaymentStatus::PARTIALLY_PAID => StateMachineTransitionActions::ACTION_PAID_PARTIALLY,
            PaymentStatus::CONFIRMING, PaymentStatus::CONFIRMED => StateMachineTransitionActions::ACTION_PROCESS,
            PaymentStatus::EXPIRED => StateMachineTransitionActions::ACTION_CANCEL,
            PaymentStatus::FAILED => StateMachineTransitionActions::ACTION_FAIL,
            default => null,
        };
    }

    /**
     * A cancelled transaction must be open before it can be paid, for example when the payment came late.
     */
    private function transition(string $id, string $action, Context $context): void
    {
        $transition = fn (string $name) => $this->stateMachine->transition(new Transition(OrderTransactionDefinition::ENTITY_NAME, $id, $name, 'stateId'), $context);
        try {
            $transition($action);
        } catch (IllegalTransitionException) {
            $transition(StateMachineTransitionActions::ACTION_REOPEN);
            $transition($action);
        }
    }

    /**
     * @return array<string, string>
     */
    private function details(OrderEntity $order, OrderTransactionEntity $transaction, Payment $payment): array
    {
        $note = '';
        foreach ($order->getTransactions() ?? [] as $other) {
            if ($payment->isPaid() && $other->getId() !== $transaction->getId() && $other->getStateMachineState()?->getTechnicalName() === OrderTransactionStates::STATE_PAID) {
                $note = 'The order has another payment that is also paid. Examine it for a double payment.';
            }
        }

        return [
            OrderFields::INVOICE => (string) $payment->invoiceId,
            OrderFields::PAYMENT => $payment->paymentId,
            OrderFields::STATUS => $payment->paymentStatus,
            OrderFields::RECEIVED => \sprintf('%s of %s %s, network %s', $payment->actuallyPaid, $payment->payAmount, strtoupper($payment->payCurrency), $payment->network),
            OrderFields::HASH => (string) $payment->payinHash,
            OrderFields::NOTE => $note,
        ];
    }

    /**
     * Shows the details in the order in the administration.
     *
     * @param array<string, string> $fields
     */
    private function show(OrderEntity $order, array $fields, Context $context): void
    {
        $this->orders->update([['id' => $order->getId(), 'customFields' => $fields]], $context);
    }

    /**
     * Names the fields of the payment that do not agree with the order.
     *
     * @return list<string>
     */
    private function mismatch(OrderTransactionEntity $transaction, OrderEntity $order, Payment $payment): array
    {
        return array_keys(array_filter([
            'invoice_id' => !\in_array($payment->invoiceId, PaymentHandler::invoiceIds($transaction), true),
            'price_currency' => strcasecmp($payment->priceCurrency, (string) $order->getCurrency()?->getIsoCode()) !== 0,
            'price_amount' => $payment->priceAmount !== Amount::text($transaction->getAmount()->getTotalPrice()),
        ]));
    }

    /**
     * Compares two decimal IDs of any length.
     */
    private function compareIds(string $a, string $b): int
    {
        return [\strlen($a), $a] <=> [\strlen($b), $b];
    }
}

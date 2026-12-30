<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment\Checkout;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Turmite\ShopwarePayment\Amount;
use Turmite\ShopwarePayment\Installer\OrderFields;
use Turmite\ShopwarePayment\Settings;
use Turmite\TurmiteException;

/**
 * Sends the customer to a Turmite invoice. Only an IPN marks the transaction paid.
 */
class PaymentHandler extends AbstractPaymentHandler
{
    /**
     * Each invoice of the transaction, because a customer can start the payment again.
     */
    public const INVOICE_IDS = 'turmite_invoice_ids';
    public const INVOICE_URL = 'turmite_invoice_url';

    /**
     * True while the finish page must say that the payment is not confirmed. That page does not load the payment state.
     */
    public const PENDING = 'turmite_pending';

    private const CANCEL = 'turmite-cancel';

    /**
     * @param EntityRepository<OrderTransactionCollection> $transactions
     */
    public function __construct(
        private readonly EntityRepository $transactions,
        private readonly EntityRepository $orders,
        private readonly Settings $settings,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(PaymentHandlerType $type, string $paymentMethodId, Context $context): bool
    {
        return false;
    }

    public function pay(Request $request, PaymentTransactionStruct $transaction, Context $context, ?Struct $validateStruct): RedirectResponse
    {
        $id = $transaction->getOrderTransactionId();
        $entity = $this->load($id, $context);
        $order = $entity->getOrder();
        $currency = $order?->getCurrency();
        $returnUrl = $transaction->getReturnUrl();
        if ($order === null || $currency === null || $returnUrl === null) {
            throw PaymentException::invalidTransaction($id);
        }
        $number = (string) $order->getOrderNumber();

        try {
            $invoice = $this->settings->client($order->getSalesChannelId())->createInvoice(
                priceAmount: Amount::text($entity->getAmount()->getTotalPrice()),
                priceCurrency: strtolower($currency->getIsoCode()),
                orderId: $number,
                orderDescription: 'Order #' . $number,
                ipnCallbackUrl: $this->urls->generate('store-api.turmite.ipn', ['transactionId' => $id], UrlGeneratorInterface::ABSOLUTE_URL),
                successUrl: $returnUrl,
                cancelUrl: $returnUrl . (str_contains($returnUrl, '?') ? '&' : '?') . self::CANCEL . '=1',
            );
        } catch (TurmiteException $e) {
            $this->logger->error('The invoice request failed.', ['order' => $number, 'status' => $e->status, 'code' => $e->errorCode, 'message' => $e->getMessage()]);
            throw PaymentException::asyncProcessInterrupted($id, 'The crypto payment could not start.');
        } catch (\InvalidArgumentException $e) {
            $this->logger->error('The invoice request failed.', ['order' => $number, 'message' => $e->getMessage()]);
            throw PaymentException::asyncProcessInterrupted($id, 'The crypto payment could not start.');
        }

        $this->transactions->update([[
            'id' => $id,
            'customFields' => [
                self::INVOICE_IDS => [...self::invoiceIds($entity), $invoice->id],
                self::INVOICE_URL => $invoice->invoiceUrl,
                self::PENDING => true,
            ],
        ]], $context);
        $this->orders->update([['id' => $order->getId(), 'customFields' => [OrderFields::INVOICE => $invoice->id]]], $context);

        return new RedirectResponse($invoice->invoiceUrl);
    }

    /**
     * Runs when the customer comes back from the invoice page.
     */
    public function finalize(Request $request, PaymentTransactionStruct $transaction, Context $context): void
    {
        if (!$request->query->getBoolean(self::CANCEL)) {
            return;
        }
        $id = $transaction->getOrderTransactionId();
        $state = $this->load($id, $context)->getStateMachineState()?->getTechnicalName();
        if (\in_array($state, [OrderTransactionStates::STATE_OPEN, OrderTransactionStates::STATE_CANCELLED], true)) {
            throw PaymentException::customerCanceled($id, 'The crypto payment did not finish.');
        }
    }

    /**
     * @return list<string>
     */
    public static function invoiceIds(OrderTransactionEntity $transaction): array
    {
        $ids = $transaction->getCustomFieldsValue(self::INVOICE_IDS);

        return \is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }

    private function load(string $id, Context $context): OrderTransactionEntity
    {
        $criteria = (new Criteria([$id]))->addAssociation('order.currency')->addAssociation('stateMachineState');

        return $this->transactions->search($criteria, $context)->getEntities()->first() ?? throw PaymentException::invalidTransaction($id);
    }
}

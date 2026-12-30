<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment\Ipn;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Turmite\ShopwarePayment\Settings;
use Turmite\Webhook;
use Turmite\WebhookException;

/**
 * Receives the payment updates of Turmite. The signature replaces the login.
 */
class IpnController
{
    public function __construct(
        private readonly TransactionUpdater $updater,
        private readonly Settings $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/store-api/turmite/ipn/{transactionId}', name: 'store-api.turmite.ipn', defaults: ['_routeScope' => ['store-api'], 'auth_required' => false], methods: ['POST'])]
    public function ipn(string $transactionId, Request $request): JsonResponse
    {
        try {
            $salesChannelId = Uuid::isValid($transactionId) ? $this->updater->salesChannelId($transactionId) : null;
            if ($salesChannelId === null) {
                return $this->answer(404, 'The order was not found.');
            }
            $secret = $this->settings->ipnSecret($salesChannelId);
            if ($secret === '') {
                return $this->answer(401, 'The sales channel has no IPN secret.');
            }
            $event = Webhook::verify($request->getContent(), $request->headers->all(), $secret);
            // Test and payout events have no payment.
            if ($event->payment !== null && !$this->updater->update($transactionId, $event->payment)) {
                $this->logger->warning('IPN for an unknown order.', ['payment' => $event->payment->paymentId]);

                return $this->answer(404, 'The order was not found.');
            }
        } catch (WebhookException $e) {
            $this->logger->warning('IPN refused.', ['transaction' => $transactionId, 'reason' => $e->failure->value]);

            return $this->answer($e->httpStatus(), $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('IPN failed.', ['transaction' => $transactionId, 'exception' => $e]);

            return $this->answer(500, 'The order was not updated.');
        }

        return $this->answer(200);
    }

    private function answer(int $status, ?string $error = null): JsonResponse
    {
        return new JsonResponse($error === null ? ['ok' => true] : ['ok' => false, 'error' => $error], $status);
    }
}

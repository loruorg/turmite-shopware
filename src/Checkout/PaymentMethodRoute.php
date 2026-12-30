<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment\Checkout;

use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Turmite\ShopwarePayment\Settings;

/**
 * Hides the payment method in a sales channel until its settings are complete.
 */
class PaymentMethodRoute extends AbstractPaymentMethodRoute
{
    public function __construct(
        private readonly AbstractPaymentMethodRoute $decorated,
        private readonly Settings $settings,
    ) {
    }

    public function getDecorated(): AbstractPaymentMethodRoute
    {
        return $this->decorated;
    }

    public function load(Request $request, SalesChannelContext $context, Criteria $criteria): PaymentMethodRouteResponse
    {
        $response = $this->decorated->load($request, $context, $criteria);
        if ($this->settings->isComplete($context->getSalesChannelId())) {
            return $response;
        }
        $methods = $response->getPaymentMethods()->filter(
            static fn (PaymentMethodEntity $method): bool => $method->getHandlerIdentifier() !== PaymentHandler::class,
        );
        $result = clone $response->getObject();
        $result->assign(['entities' => $methods, 'elements' => $methods->getElements(), 'total' => $methods->count()]);

        return new PaymentMethodRouteResponse($result);
    }
}

<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment\Installer;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Turmite\ShopwarePayment\Checkout\PaymentHandler;

/**
 * The payment method in the shop settings. The merchant changes its name and description there.
 */
final class PaymentMethod
{
    public const TECHNICAL_NAME = 'payment_turmite';

    public function __construct(
        private readonly EntityRepository $paymentMethods,
        private readonly EntityRepository $plugins,
    ) {
    }

    public function install(string $pluginClass, Context $context): void
    {
        $pluginId = $this->plugins->searchIds(
            (new Criteria())->addFilter(new EqualsFilter('baseClass', $pluginClass)),
            $context,
        )->firstId();
        $id = $this->id($context);
        if ($id !== null) {
            $this->paymentMethods->update([['id' => $id, 'pluginId' => $pluginId]], $context);

            return;
        }

        $this->paymentMethods->create([[
            'handlerIdentifier' => PaymentHandler::class,
            'technicalName' => self::TECHNICAL_NAME,
            'pluginId' => $pluginId,
            'afterOrderEnabled' => true,
            'active' => false,
            'translations' => [
                'en-GB' => [
                    'name' => 'Crypto',
                    'description' => 'Pay with cryptocurrency. The next page shows the amount and the address.',
                ],
                'de-DE' => [
                    'name' => 'Krypto',
                    'description' => 'Zahle mit Kryptowährung. Die nächste Seite zeigt den Betrag und die Adresse.',
                ],
            ],
        ]], $context);
    }

    public function setActive(bool $active, Context $context): void
    {
        $id = $this->id($context);
        if ($id !== null) {
            $this->paymentMethods->update([['id' => $id, 'active' => $active]], $context);
        }
    }

    private function id(Context $context): ?string
    {
        return $this->paymentMethods->searchIds(
            (new Criteria())->addFilter(new EqualsFilter('handlerIdentifier', PaymentHandler::class)),
            $context,
        )->firstId();
    }
}

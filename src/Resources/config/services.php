<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRoute as CorePaymentMethodRoute;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Turmite\ShopwarePayment\Administration\ApiTestController;
use Turmite\ShopwarePayment\Checkout\PaymentHandler;
use Turmite\ShopwarePayment\Checkout\PaymentMethodRoute;
use Turmite\ShopwarePayment\Ipn\IpnController;
use Turmite\ShopwarePayment\Ipn\TransactionUpdater;
use Turmite\ShopwarePayment\Settings;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();
    $logger = service('monolog.logger.turmite_payment');

    $services->set(Settings::class)->args([service(SystemConfigService::class)]);

    $services->set(PaymentHandler::class)
        ->args([service('order_transaction.repository'), service('order.repository'), service(Settings::class), service('router'), $logger])
        ->tag('shopware.payment.method');

    // Inside the cache of the core (its priority is -1000), because the Store API of 6.6 calls that cache directly.
    // The core notes the settings that a route reads, and drops the cached answer when one of them changes.
    $services->set(PaymentMethodRoute::class)
        ->decorate(CorePaymentMethodRoute::class)
        ->args([service('.inner'), service(Settings::class)]);

    $services->set(TransactionUpdater::class)
        ->args([service(Connection::class), service('order_transaction.repository'), service('order.repository'), service(StateMachineRegistry::class), $logger]);

    $services->set(IpnController::class)
        ->args([service(TransactionUpdater::class), service(Settings::class), $logger])
        ->public()
        ->tag('controller.service_arguments');

    $services->set(ApiTestController::class)
        ->public()
        ->tag('controller.service_arguments');
};

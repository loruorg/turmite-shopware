<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->import('../../Ipn/IpnController.php', 'attribute');
    $routes->import('../../Administration/ApiTestController.php', 'attribute');
};

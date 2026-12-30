<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment;

use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Turmite\ShopwarePayment\Installer\OrderFields;
use Turmite\ShopwarePayment\Installer\PaymentMethod;

// The zip has the libraries of the plugin. A Composer installation has them in the project.
if (is_file(\dirname(__DIR__) . '/vendor/autoload.php')) {
    require_once \dirname(__DIR__) . '/vendor/autoload.php';
}

class TurmitePayment extends Plugin
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        (new YamlFileLoader($container, new FileLocator($this->getPath() . '/Resources/config/packages')))->load('monolog.yaml');
    }

    public function install(InstallContext $installContext): void
    {
        $this->paymentMethod()->install(static::class, $installContext->getContext());
        $this->orderFields()->install($installContext->getContext());
    }

    public function update(UpdateContext $updateContext): void
    {
        $this->paymentMethod()->install(static::class, $updateContext->getContext());
        $this->orderFields()->install($updateContext->getContext());
    }

    public function activate(ActivateContext $activateContext): void
    {
        $this->paymentMethod()->setActive(true, $activateContext->getContext());
    }

    public function deactivate(DeactivateContext $deactivateContext): void
    {
        $this->paymentMethod()->setActive(false, $deactivateContext->getContext());
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        // Orders refer to the payment method, so it stays in the shop without being active.
        $this->paymentMethod()->setActive(false, $uninstallContext->getContext());
        if (!$uninstallContext->keepUserData()) {
            $this->orderFields()->remove($uninstallContext->getContext());
        }
    }

    private function paymentMethod(): PaymentMethod
    {
        return new PaymentMethod($this->repository('payment_method.repository'), $this->repository('plugin.repository'));
    }

    private function orderFields(): OrderFields
    {
        return new OrderFields($this->repository('custom_field_set.repository'));
    }

    private function repository(string $id): EntityRepository
    {
        $repository = $this->container?->get($id);
        \assert($repository instanceof EntityRepository);

        return $repository;
    }
}

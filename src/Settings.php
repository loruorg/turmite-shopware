<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment;

use Shopware\Core\System\SystemConfig\SystemConfigService;
use Turmite\Http\CurlTransport;
use Turmite\TurmiteClient;

/**
 * The plugin settings of a sales channel.
 */
class Settings
{
    private const DOMAIN = 'TurmitePayment.config.';
    private const TIMEOUT = 20;

    public function __construct(private readonly SystemConfigService $config)
    {
    }

    /**
     * True when the plugin has all that a payment needs.
     */
    public function isComplete(?string $salesChannelId): bool
    {
        return $this->serverUrl($salesChannelId) !== ''
            && $this->apiKey($salesChannelId) !== ''
            && $this->ipnSecret($salesChannelId) !== '';
    }

    public function ipnSecret(?string $salesChannelId): string
    {
        return $this->value('ipnSecret', $salesChannelId);
    }

    /**
     * @throws \InvalidArgumentException When the URL or the key is empty or not valid.
     */
    public function client(?string $salesChannelId): TurmiteClient
    {
        return self::makeClient($this->serverUrl($salesChannelId), $this->apiKey($salesChannelId));
    }

    /**
     * @throws \InvalidArgumentException When the URL or the key is empty or not valid.
     */
    public static function makeClient(string $serverUrl, #[\SensitiveParameter] string $apiKey): TurmiteClient
    {
        return new TurmiteClient($serverUrl, $apiKey, new CurlTransport(self::TIMEOUT));
    }

    private function serverUrl(?string $salesChannelId): string
    {
        return $this->value('serverUrl', $salesChannelId);
    }

    private function apiKey(?string $salesChannelId): string
    {
        return $this->value('apiKey', $salesChannelId);
    }

    private function value(string $name, ?string $salesChannelId): string
    {
        return trim($this->config->getString(self::DOMAIN . $name, $salesChannelId));
    }
}

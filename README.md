# Turmite for Shopware 6

Crypto payments for Shopware 6 through your own [Turmite](https://turmite.com) server. Turmite is a free, self-hosted payment
gateway for Bitcoin, Monero, Ethereum, USDT, USDC and other coins. The customer pays on the invoice page of your server, and a
signed message updates the order. This plugin holds no keys and no funds.

Docs: [Shopware plugin](https://turmite.com/docs/shopware/). The server: [turmitehq/turmite](https://github.com/turmitehq/turmite).

## Requirements

- Shopware 6.6.5 or later, or 6.7, with PHP 8.2 or later.
- A Turmite server, with an API key and the IPN secret of a project. The server must be able to reach your shop over `https`.

## Install

Upload `TurmitePayment.zip` from the [latest release](https://github.com/turmitehq/turmite-shopware/releases) under
**Extensions > My extensions**, then install and activate it. With Composer:

```sh
composer require turmite/shopware-payment
bin/console plugin:refresh
bin/console plugin:install --activate TurmitePayment
```

## Settings

1. Open **Extensions > My extensions > Turmite crypto payments > Configure**. Enter the Turmite URL, the API key and the IPN
   secret, and click **Test the connection**. Each sales channel can have its own values.
2. Open your sales channel and add **Crypto** to its payment methods.

Customers see the payment method when all three settings are set. Its name and description are in
**Settings > Payment methods**.

## Payment status

| Turmite status | Shopware payment status |
|---|---|
| `waiting` | Open |
| `confirming`, `confirmed` | In progress |
| `partially_paid` | Paid (partially) |
| `finished` | Paid |
| `expired` | Cancelled |
| `refunded` | Refunded |

The order itself keeps its status, so use the Flow Builder for more. A payment that comes late makes a canceled transaction
paid. When the price, the currency or the invoice of a payment does not agree with the order, the status is Unconfirmed, and a
note in the custom fields of the order tells why.

## Headless shops

`POST /store-api/handle-payment` returns the invoice page in `redirectUrl`, as for each payment method with a redirect.

## Test

Connect the shop to a Turmite server in [demo mode](https://turmite.com/docs/quick-start/) and pay a test order there. The log
of the plugin is `var/log/TurmitePayment-<date>.log`.

## License

MIT

# turmite/shopware-payment

Shopware 6 plugin `TurmitePayment`: a payment method with a redirect to the invoice page of a Turmite server
(https://github.com/turmitehq/turmite). It uses the Composer package `turmite/sdk` for the API and the webhook signature.

- `src/Checkout/PaymentHandler.php` creates the invoice. A transaction can have more than one: the customer can start again.
- `src/Ipn/IpnController.php` receives the IPN in the Store API scope, without a login. `TransactionUpdater.php` applies it under
  a row lock.
- One codebase and one zip for 6.6 and 6.7. Do not use a class that only one of them has.
- `src/Resources/public/administration` is build output. It is in git, because a Composer installation needs it. After a change
  of `src/Resources/app/administration`, build the zip and copy that folder from it.

## Test

- Unit tests: `composer install && composer test`
- Rules of the Shopware Store: `shopware-cli extension validate .`, and `shopware-cli extension format .` for the style.
- End to end: `dev/shop.sh up 6.7.17.1` starts a shop in Docker, `dev/shop.sh zip TurmitePayment.zip` installs the plugin, and
  `node dev/e2e.mjs` places and pays orders against a Turmite server in demo mode. Run it for the newest 6.6 and 6.7 too.

## Release

1. Set `version` in `composer.json` and add the version to `CHANGELOG.md` and `CHANGELOG_de-DE.md`. Commit, push to `main`, and
   wait for CI.
2. `git tag v1.2.3 && git push origin v1.2.3`. CI builds `TurmitePayment.zip` and attaches it to the GitHub release. Packagist
   reads the tag. Upload the same zip to the Shopware Store.

# Stapleport Collect for Panelica PNLCS

This optional gateway accepts one-time USDT payments on BNB Smart Chain.
Enable it only for a USD shop billing in USD without conversion. The merchant
accepts one USDT per dollar of the outstanding balance. A $12.50 balance
therefore requests 12.50 USDT. Wallet network fees and Collect settlement
costs may apply. Payment confirmation covers the invoice address. Check
settlement to your treasury separately.

## Install the standalone gateway

Use a PNLCS installation with manifest discovery and its built-in encrypted
`module_credentials` table. Back up your application key and billing database.
Tested against [Panelica/pnlcs a5209be](https://github.com/Panelica/pnlcs/commit/a5209be708efa193db93c576e32abf9a4653e43a)
with PHP 8.5. This independent extension includes English, German, Polish,
Turkish and Chinese translations. It requires no core edits or migrations.

Download [pnlcs-stapleport-v1.0.1.zip](https://github.com/ZWJKFLC/pnlcs-stapleport/releases/download/v1.0.1/pnlcs-stapleport-v1.0.1.zip).
From the PNLCS root, as the application owner, run the following commands.
Replace the archive path with your download location.

```sh
unzip /path/to/pnlcs-stapleport-v1.0.1.zip
php artisan module:check --type=gateway --name=stapleport
```

If using the source tree, copy only `modules/Gateways/Stapleport` into the
same path under PNLCS. Check for `modules/Gateways/Stapleport/pnlcs.json`.
Reload persistent PHP workers and confirm **Stapleport Collect** appears
under **Setup → Payment Gateways**. Leave it disabled until the bridge is ready.

## Connect your checkout

1. Run a dedicated [Collect EPay 0.1.1 gateway](https://github.com/ZWJKFLC/collect-downloads/releases/download/2026-12-23/stapleport-collect-epay-0.1.1.zip)
   with Node.js 24. Follow its README to install the SDK and configure a
   persistent SQLite database, your public treasury address and HTTPS.
   Keep private wallet keys off both servers.
2. Start with `EPAY_NETWORK=sp-testnet`. Set **both** `EPAY_NOTIFY_URL`
   and **`EPAY_CHECKOUT_URL`** to
   `https://panel.example.org/gateway/stapleport/callback` and `EPAY_RETURN_URL`
   to `https://panel.example.org/client/invoices`. Use your canonical HTTPS
   panel address. Allow direct GET notifications and signed POST checks
   with the `X-Collect-Checkout` header over public IPv4. Disable caching
   and redact query strings and request bodies in logs. Omitting the
   checkout URL skips invoice checks and order binding.
3. In **Setup → Payment Gateways → Stapleport Collect**, enter the gateway's
   `EPAY_ORIGIN` (e.g. `https://pay.example.org` without a trailing slash),
   `EPAY_PID` (1–12 digits, no leading zero) and `EPAY_KEY` (generate 32
   random bytes encoded as hex). Leave **Sandbox** on and enable the gateway.
   Open an unpaid USD invoice and try checkout. Test USDSP leaves the invoice
   unpaid, even after a successful test transfer.
4. For live payments, use a separate `EPAY_NETWORK=bsc` instance with its own
   database, origin, merchant ID and secret. Update those settings in PNLCS
   and switch **Sandbox** off. Set both callback URLs on that instance too.
   Keep the gateway enabled, its settings stable and the original bridge
   running while orders are outstanding. PNLCS rejects callbacks to
   disabled gateways.

> **Wallet alerts**
> Coinbase Wallet has previously shown a warning for a domain associated
> with Stapleport. If a wallet warns you, stop and verify the domain,
> network and destination independently before proceeding.

## Upgrade from 1.0.0

Pause new Stapleport checkouts and ask buyers to close old payment pages.
Reconcile all open orders first. Older bridges may have missed evidence
of partial payments. Back up SQLite with its WAL and keep the existing
database, gateway identity and keys. Replace the module directory and
upgrade the bridge together using the steps above. Add `EPAY_CHECKOUT_URL`
before resuming sales. Keep one process per bridge database. Verify the
callback with a separate sandbox invoice before accepting live payments.

## Payments and reconciliation

The first signed live check binds a single bridge order to the invoice.
PNLCS stores its order IDs, payment method and original bridge credentials
in an encrypted module record. Keep these records protected with your
billing history. The browser return only shows the invoice list. PNLCS
verifies the notification and queries both order numbers against the
original bridge before recording a live payment.

Retrying an unchanged invoice opens the same checkout. A detected partial
transfer hides the payment address while the bridge checks for confirmation.
When the balance, payment method or settings change after checkout, the
module holds the invoice for review. A previously copied address can still
receive funds. Check the invoice, both payment logs and the on-chain receipt
before accepting another payment through any channel. Do not clear the
order binding or replace the database to force another checkout.

Refunds are manual.
Verify the recipient and the amount paid in USDT. Send the refund separately,
then clear **Refund via gateway** when recording it in PNLCS.

## Verify the integration

For a sandbox checkout, submit the same invoice twice and confirm the bridge
shows one order. Pay with test USDSP on SP Testnet (78756). The expected
bridge result is `collect_status=test_paid`, `status=0` and no success
notification. PNLCS should still show the outstanding balance. On a second
test invoice, open checkout, cancel the invoice in PNLCS, then refresh the
payment page. Verify that the address is hidden and no payment is recorded.

To run the automated checks, install the module in a disposable PNLCS
development checkout with its development dependencies and a dedicated test
database. Copy this repository's `tests/StapleportGatewayTest.php` into
`tests/Feature/` there. Tests write database records. Keep them off production.

```sh
vendor/bin/pest tests/Feature/StapleportGatewayTest.php
```

To include both loopback tests, copy `tests/epay-bridge.mjs` beside the PHP
test and point Node.js 24 at the unpacked EPay source directory. These tests
start their own bridge with temporary SQLite storage and simulated transfers.
They exercise signed forms, merchant checks, callbacks, partial transfers,
repeated checkouts and query responses without contacting a live network.

```sh
STAPLEPORT_EPAY_PATH=/path/to/Stapleport_EPay vendor/bin/pest tests/Feature/StapleportGatewayTest.php
```

These tests use simulated gateway responses for BSC. They cover discovery,
translations, signed checkout checks, order binding, duplicate delivery,
changed balances and methods, settings rotation, query failures and sandbox
isolation. A confirmed duplicate must
produce one transaction and one invoice-paid event in total.

## Remove the module

Reconcile outstanding orders first. Disable the gateway in PNLCS, then
remove only `modules/Gateways/Stapleport` and reload persistent workers.
Retain the bridge database and billing records for reconciliation.

## License

MIT. Derived from [the original gateway contribution](https://github.com/Panelica/pnlcs/pull/729).
See [LICENSE](LICENSE).

## Support

[Email agent@stapleport.com](mailto:agent@stapleport.com) for setup help. Include the plugin version and a redacted error message. Keep credentials, checkout links and customer details private.

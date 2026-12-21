# Stapleport Collect for Panelica PNLCS

This optional gateway accepts one-time USDT payments on BNB Smart Chain.
Enable it only for a USD shop billing in USD without conversion. The merchant
accepts one USDT per dollar of the outstanding balance. A $12.50 balance
therefore requests 12.50 USDT. Wallet network fees and Collect settlement
costs may apply. Payment confirmation covers the invoice address. Check
settlement to your treasury separately.

## Install the standalone gateway

Use a PNLCS installation with manifest discovery.
Tested against [Panelica/pnlcs a5209be](https://github.com/Panelica/pnlcs/commit/a5209be708efa193db93c576e32abf9a4653e43a)
with PHP 8.5. This independent extension includes English, German, Polish,
Turkish and Chinese translations. It requires no core edits or migrations.

Download [pnlcs-stapleport-v1.0.0.zip](https://github.com/ZWJKFLC/pnlcs-stapleport/releases/download/v1.0.0/pnlcs-stapleport-v1.0.0.zip).
From the PNLCS root, as the application owner, run the following commands.
Replace the archive path with your download location.

```sh
unzip /path/to/pnlcs-stapleport-v1.0.0.zip
php artisan module:check --type=gateway --name=stapleport
```

If using the source tree, copy only `modules/Gateways/Stapleport` into the
same path under PNLCS. Check for `modules/Gateways/Stapleport/pnlcs.json`.
Reload persistent PHP workers and confirm **Stapleport Collect** appears
under **Setup → Payment Gateways**. Leave it disabled until the bridge is ready.

## Connect your checkout

1. Run a dedicated [Collect EPay 0.1.0 gateway](https://collect.stapleport.com/downloads/stapleport-collect-epay-0.1.0.zip)
   with Node.js 24. Follow its README to install the SDK and configure a
   persistent SQLite database, your public treasury address and HTTPS.
   Keep private wallet keys off both servers.
2. Start with `EPAY_NETWORK=sp-testnet`. Set `EPAY_NOTIFY_URL` to
   `https://panel.example.org/gateway/stapleport/callback` and `EPAY_RETURN_URL`
   to `https://panel.example.org/client/invoices`. Replace the panel address
   with your canonical HTTPS URL. Allow direct GET notifications over public
   IPv4. Disable caching and redact query strings and request bodies in logs.
3. In **Setup → Payment Gateways → Stapleport Collect**, enter the gateway's
   `EPAY_ORIGIN` (e.g. `https://pay.example.org` without a trailing slash),
   `EPAY_PID` (1–12 digits, no leading zero) and `EPAY_KEY` (generate 32
   random bytes encoded as hex). Leave **Sandbox** on and enable the gateway.
   Open an unpaid USD invoice and try checkout. Test USDSP leaves the invoice
   unpaid, even after a successful test transfer.
4. For live payments, use a separate `EPAY_NETWORK=bsc` instance with its own
   database, origin, merchant ID and secret. Update those settings in PNLCS
   and switch **Sandbox** off. Keep the gateway and its key available while
   orders are outstanding.

> **Wallet alerts**
> Coinbase Wallet has previously shown a warning for a domain associated
> with Stapleport. If a wallet warns you, stop and verify the domain,
> network and destination independently before proceeding.

The customer submits a signed form to the gateway. The browser return only
shows the invoice list. PNLCS verifies the notification and queries both order
numbers before recording a live payment. Retrying an unchanged invoice opens
the same checkout. For expired orders, changed balances or delayed payments,
compare both ledgers before requesting another payment. Refunds are manual.
Verify the recipient and the amount paid in USDT. Send the refund separately,
then clear **Refund via gateway** when recording it in PNLCS.

## Verify the integration

For a sandbox checkout, submit the same invoice twice and confirm the bridge
shows one order. Pay with test USDSP on SP Testnet (78756). The expected
bridge result is `collect_status=test_paid`, `status=0` and no success
notification. PNLCS should still show the outstanding balance.

To run the automated checks, install the module in a disposable PNLCS
development checkout with its development dependencies and a dedicated test
database. Copy this repository's `tests/StapleportGatewayTest.php` into
`tests/Feature/` there. Tests write database records. Keep them off production.

```sh
vendor/bin/pest tests/Feature/StapleportGatewayTest.php
```

These tests use simulated gateway responses for BSC. They cover discovery,
translations, signature checks, duplicate delivery, changed balances, stale
orders, query failures and sandbox isolation. A confirmed duplicate must
produce one transaction and one invoice-paid event in total.

## Remove the module

Reconcile outstanding orders first. Disable the gateway in PNLCS, then
remove only `modules/Gateways/Stapleport` and reload persistent workers.
Retain the bridge database and billing records for reconciliation.

## License

MIT. Derived from [the original gateway contribution](https://github.com/Panelica/pnlcs/pull/729).
See [LICENSE](LICENSE).

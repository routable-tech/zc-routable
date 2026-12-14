# Routable Payments for Zen Cart

Card and local payment methods for Zen Cart 2.2+ through your Routable account: the payment page or card fields in
the checkout, the webhook set up for you, refunds from the order page.

Shoppers never see the name Routable: the checkout shows your own label (default "Online Card Payment"), and every
message, page and logo is neutral.

## Requirements

- Zen Cart 2.2.0 or later (the plugin uses its webhook mode).
- PHP 8.2 or later with curl and JSON.
- The store on https (webhooks are only sent to https addresses).
- A Routable account, its API endpoint and a secret key with full access (and, for card fields, its public key).

## Install

1. Unzip `Routable-v0.1.6.zip` into the store's `zc_plugins/` folder (it makes `zc_plugins/Routable/v0.1.6/`).
2. Admin → Modules → Plugin Manager → Routable Payments → Install.
3. Admin → Modules → Payment → Routable → Install. This adds the order statuses "Awaiting payment", "Payment failed"
   and "Refunded" (or uses ones you have with those names) and copies `routable_webhook.php` into the store's folder.
4. Admin → Modules → Routable connection: enter the API endpoint and keys, then Connect. The webhook is set up there.
5. Modules → Payment → Routable → Edit: set Enable to True and pick the options.

## How a payment goes

1. The shopper picks the payment method and confirms the order. Zen Cart creates the order with the status
   "Awaiting payment" and sends its order email.
2. The plugin starts the payment:
   - **Redirect** (Lite accounts always): the shopper goes to the payment page and comes back to the order's
     confirming page.
   - **Inline** (Pro): the card fields sit on the confirmation page; the card is charged when the order is
     confirmed. 3-D Secure, when asked, opens and comes back to the confirming page.
3. The confirming page checks the payment every few seconds and sends the shopper on: to Zen Cart's thank-you page
   once paid, or to the order's page to pay again (with why) after a decline. A method paid later with a voucher
   (Multibanco) shows the details to pay with there instead; the order stays "Awaiting payment" until it's paid,
   and fails if it isn't by the voucher's date. A crypto payment that came short waits the same way, with a note the
   customer never sees of how much arrived and how much is left; they can pay the rest on the payment page.
   The order's pages carry their own styles (`assets/css/order.css`, in your template's colours and fonts); a
   template override of `tpl_routable_order_default.php` can restyle around them.
4. The webhook settles the order even if the shopper never comes back: paid → your paid status ("Processing" by
   default), failed → "Payment failed".

Every request that creates a payment or refund carries an idempotency key, and the order is locked while it's paid,
so a double click, a retry or a lost answer never makes a second payment. A payment is only ever applied to an order
for that order's own total.

## Options (Modules → Payment → Routable)

| Option | What it does |
| --- | --- |
| Enable | Offer the method at checkout (only once connected). |
| Checkout label, Description | What shoppers see. |
| Payment logos, Logo position | Card and method logos beside the label. |
| Payment form | Redirect (payment page) or Inline (card fields; Pro). |
| Payment methods at checkout | One option (the payment page offers every way to pay), or the methods you tick, each with its logo under the label and shown only in a currency it takes (Kakao Pay KRW, Multibanco EUR). Card is always last. The method picked is the one paid with. |
| Methods to show | Tick boxes. Name each method as you like, or leave it blank for its own name. With none ticked, the payment page offers every way to pay. |
| Checkout language | The payment page's and card fields' language, or the shopper's store language. |
| Order lines | Send the order's lines with the payment (only when they add up to the total exactly). |
| Card fields theme and colours | Inline only. |
| Order statuses | Paid, awaiting payment, failed and refunded. |
| Payment zone, Sort order | As any payment module. |
| Debug, request, response and webhook logs | Written to the store's logs folder as `routable-*.log`. Card data, keys and secrets are never logged. |

The routing profile and checkout brand are picked on the Routable connection page, from your account's lists.

## Refunds

Open the order in Admin → Customers → Orders → Additional payment options: the payment, what's left to refund, its
refunds and a refund form (an empty amount refunds the rest). Refunds made in your Routable dashboard show on the
order too. Once the whole order is refunded it moves to the refunded status.

## The account check

Zen Cart has no scheduler, so the account (its name and Pro or Lite mode) is checked again at most once a day, when
an admin opens the Routable connection page. Opening that page also sets the webhook up again if it's
missing, or adds the events a new version of the plugin listens to (upgrading in Plugin Manager does that too).

## Uninstall

Modules → Payment → Routable → Remove takes the module's options, deletes the webhook at Routable and removes
`routable_webhook.php`; the connection is kept. Plugin Manager → Uninstall also removes the connection (keys
included) and the admin page. The plugin's tables, which hold the orders' payment and refund records, are kept.

## Development

```sh
composer install          # also copies the PHP SDK into vendor-prefixed/ under Routable\ZenCart\Vendor\
composer check            # PSR-12, PHPStan level 8, PHPUnit
node --test tests/js/*.test.js
tools/build-zip.sh        # dist/Routable-<version>.zip
php tools/zip-check.php dist/Routable-v0.1.6.zip  # only the runtime files, all there, the SDK prefixed
tools/zc-check.sh dist/Routable-v0.1.6.zip latest # lint it inside a real Zen Cart release (or a tag, like v2.2.1)
```

CI (`.github/workflows/ci.yml`) runs all of that on every push to master and every pull request: the PHP tests on PHP
8.2 to 8.5, PHPStan, coding standards, the Composer checks and audit, the JS tests, and the zip, built once, checked,
then put into Zen Cart v2.2.1 (the oldest 2.2 tagged on GitHub) on PHP 8.2 and the latest Zen Cart on PHP 8.5. There
it checks that every PHP file parses and that the Zen Cart functions, installer class and checkout notifier the plugin
uses are there. It warns when the manifest's `zcVersions` doesn't list that Zen Cart. No store is installed: Zen Cart
has no command-line installer.

## Releasing

1. Merge a commit that sets `pluginVersion` in `plugin/manifest.php` to `vX.Y.Z` and adds a `## vX.Y.Z` section to
   CHANGELOG.md.
2. Actions → Release → Run workflow, on master, with the version `X.Y.Z` (no v).

The release first checks that the version is above every released one, matches the manifest and has its own
changelog section (`tools/release-check.php`). Then it runs all of CI on that commit. Only when everything passes does
it tag `vX.Y.Z` and publish the GitHub release, with the changelog section as its notes and the zip CI checked
attached twice: as `Routable-vX.Y.Z.zip`, and as `zc-routable.zip` so
`https://github.com/routable-tech/zc-routable/releases/latest/download/zc-routable.zip` (the docs' download link)
always gives the newest. Upload that zip to the Zen Cart plugins directory by hand.

The tests run Zen Cart's database on SQLite with its functions stubbed. The plugin's shopper text is in
`catalog/includes/languages/english/modules/payment/lang.routable.php`; a test keeps it in step with the code's
defaults and checks it never names Routable.

## Licence

GPL-2.0-or-later.

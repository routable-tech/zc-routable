# Changelog

## v0.1.5 — 2026-12-10

- Hebrew is a checkout language: the payment page and card fields, right to left.

## v0.1.4 — 2026-12-10

- A customer who goes back to the store from PayPal, Klarna or their bank's check and pays again is taken back to that
  payment, where they can finish it or choose another way to pay. Before, they saw "A payment for this order is still in
  progress" and couldn't pay.

## v0.1.3 — 2026-12-10

- Methods to show: each method has a tick box, its logo and a box for your own name for it. Blank keeps its own name.
- At checkout and on the order's pay page, the methods show their logos, card is last, and one is always picked already:
  card, or the first when card isn't shown.
- The order and its emails show the method the customer picked.
- With no method ticked, the payment page offers every way to pay, where the checkout used to stop the customer.
- When none of your ticked methods takes the order's currency, the module isn't offered.

## v0.1.2 — 2026-12-10

- Crypto as a method on its own, with its logo, and among the payment logos.
- An order whose crypto payment came short stays "Awaiting payment", with a note of how much arrived and how much is
  left that the customer never sees, and another when more arrives. The customer can pay the rest on the payment page
  for 3 days from the first coins, and the order is marked paid once it arrives. No new payment can be started on it
  meanwhile.
- Money that reaches a payment after it was closed is noted on the order, so you can ship it or refund the money.
- Upgrading adds the new events to your webhook. If it can't, opening the Routable connection page does.
- Needs the Routable PHP SDK 0.3.0.

## v0.1.1 — 2026-12-09

- Afterpay / Clearpay, Affirm, Amazon Pay, Cash App Pay, Kakao Pay and Multibanco as methods on their own, each with
  its logo, and among the payment logos.
- A method shows at checkout and on the order's pay page only when it takes the order's currency: Kakao Pay only for
  KRW, Multibanco only for EUR.
- Multibanco with a voucher: the order stays "Awaiting payment" (Zen Cart never cancels it) and its own page shows the
  entity, reference, amount and pay-by date with View voucher; the admin's order page shows the same details (never
  the link) and a note the customer never sees records them. Paid later, the order is marked paid as usual; unpaid
  by the voucher's date, it fails. No email is sent for the voucher.
- The iDEAL | Wero logo now matches the payment page's.
- Needs the Routable PHP SDK 0.2.2.

## v0.1.0 — 2026-12-08

First release.

- Payment module for Zen Cart 2.2+: redirect (payment page) or inline (card fields, Pro), one option or each method
  on its own (card, PayPal, Klarna, iDEAL | Wero, Bancontact, P24, Trustly), payment logos, checkout language, order
  lines, card fields appearance.
- Order first ("Awaiting payment"), then paid; the confirming page and webhooks settle it. Idempotency keys, an order
  lock and a saved pending request make sure one order is never paid twice.
- The order's own page to confirm, pay again after a decline, or say thank you, opened only with the order's key.
- The webhook set up, checked and repaired from the Routable connection page; signed deliveries only.
- Refunds from the admin's order page; refunds and disputes made elsewhere noted on the order.
- Nothing the shopper sees names Routable.

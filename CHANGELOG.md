# Changelog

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

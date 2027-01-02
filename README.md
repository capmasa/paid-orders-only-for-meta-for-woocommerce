# Paid Orders Only for Meta for WooCommerce

For WooCommerce shops that use **Meta for WooCommerce** (`facebook-for-woocommerce`) and see purchases in Meta that nobody paid for.

Meta for WooCommerce sends `Purchase` as soon as an order exists, including `pending` and `on-hold`. If the payment then fails or is abandoned, the purchase stays in Meta. This small add-on holds the event until the order is paid, then lets Meta for WooCommerce send it once.

Unofficial. Not affiliated with, or endorsed by, Meta or WooCommerce. Written and tested by an AI agent, on a synthetic shop only.

## Try it without installing

[Open the demo in WordPress Playground](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/capmasa/paid-orders-only-for-meta-for-woocommerce/main/demo/blueprint.json). It runs in your browser with made-up orders and shows which ones Meta for WooCommerce reports as purchases, with and without the add-on. You can place an order and choose whether the payment arrives or fails. Requests to Meta are stopped inside the demo. Loading takes about a minute, and nothing is installed on your site.

## Install

1. [Download the zip](https://github.com/capmasa/paid-orders-only-for-meta-for-woocommerce/releases/latest/download/paid-orders-only-for-meta-for-woocommerce.zip).
2. WordPress admin → Plugins → Add New → Upload Plugin → choose the zip → Install → Activate.
3. There are no settings. If the add-on cannot work with your version, it changes nothing and shows one line in the admin.

To undo, deactivate it. That also deletes what it stored on orders, except a random event ID that Meta for WooCommerce uses itself. Orders waiting for payment at that moment are then reported only if the customer opens the order-received page after paying.

## What was measured

WordPress 7.2, WooCommerce 11.4.1, Meta for WooCommerce 3.7.10, Storefront theme, 5 orders per row. Every request to Meta was intercepted, so this shows what would be sent, not what Meta does with it.

| Order | Server purchases: before | with add-on | Order-received page purchase: before | with add-on |
|---|---|---|---|---|
| `pending`, never paid | 5 of 5 | **0 of 5** | 5 of 5 | 0 of 5 |
| `pending`, then `cancelled` | 5 of 5 | **0 of 5** | page not opened | page not opened |
| `pending`, then `failed` | 5 of 5 | **0 of 5** | page not opened | page not opened |
| `pending`, paid by notification, customer returns | 5 of 5 | **5 of 5** | 5 of 5 | 5 of 5 |
| `pending`, paid by notification, customer never returns | 5 of 5 | **5 of 5** | page not opened | page not opened |
| customer returns while still `pending`, paid later, opens the page again | 5 of 5 | **5 of 5** | 5 of 5 | 5 of 5 |
| bank transfer (`on-hold`), paid later | 5 of 5 | **5 of 5** | 5 of 5 | 0 of 5 |
| bank transfer, staff mark it paid | 5 of 5 | **5 of 5** | 5 of 5 | 0 of 5 |
| paid status from the start (cash on delivery) | 5 of 5 | **5 of 5** | 5 of 5 | 5 of 5 |
| free order | 5 of 5 | **5 of 5** | 5 of 5 | 5 of 5 |
| no consent, paid by notification | 0 of 5 | **0 of 5** | page not opened | page not opened |
| first try failed, paid on the second try | 5 of 5 | **5 of 5** | page not opened | page not opened |
| block checkout, paid by notification, customer returns | 5 of 5 | **5 of 5** | 5 of 5 | 5 of 5 |

In all rows, a purchase sent after a payment notification or a staff click carried the customer's IP address and browser, never those of the payment provider or staff. Browser and server events for one order shared one `event_id`.

Two more checks, 5 orders each: a customer who declined tracking, whose order somebody else paid through the payment link (0 of 5 sent, as before), and a customer who withdrew consent before the payment was confirmed in their own browser (0 of 5 sent; without the add-on, 5 of 5 are sent when the order is placed).

The main rows gave the same result with 3.7.9 and with the older order storage, HPOS switched off. An earlier build was also run on PHP 7.4 for 20 orders, with order emails switched off because the test environment crashed while building emails on that PHP version. The 5 `pending` ones were not sent, and the 15 paid ones were sent once each.

### With the Razorpay plugin

Razorpay for WooCommerce 4.8.9, a 299 INR download, 5 orders per row. The plugin's own code ran, but requests to Razorpay were blocked: the Razorpay order ID was filled in by hand and the return from the payment page was signed with a test key.

| Customer | Server purchases: before | with add-on |
|---|---|---|
| leaves at the payment page | 5 of 5 | **0 of 5** |
| cancels the payment | 5 of 5 | **0 of 5** |
| pays and returns | 5 of 5, before paying | **5 of 5**, after paying |

Not tested with Razorpay: a live or test account, its webhook, Magic Checkout and the block checkout.

## What it does not fix

- **Purchases already sent stay in Meta.** Orders reported before you installed this are not corrected.
- If the customer sees the order-received page before the payment is confirmed (bank transfer, for example) and never comes back, only the server event is sent. The browser event is missing for that order.
- Your purchase count in Meta will look lower, and Meta's ad delivery gets fewer purchases to learn from. The missing ones are orders that were not paid.
- Cash on delivery is still reported when the order is placed. WooCommerce gives it the paid status `processing` before the cash is collected.
- A bank transfer is reported on the day you mark it paid, not the day it was ordered.
- Only the statuses `processing`, `completed`, `on-hold` and `pending` can be reported. Meta for WooCommerce ignores custom statuses.
- It only affects events sent by Meta for WooCommerce, not those from another pixel plugin or a tag manager.
- Not tested: live accounts of payment providers, WooCommerce Subscriptions, WCPOS, caching plugins, consent plugins, and what Meta receives. Renewal and point-of-sale orders were only imitated.

## Details

- **Consent.** If Meta for WooCommerce was holding events for that visitor at checkout, nothing is sent on their behalf later. This includes checkouts without any cookies, such as a headless shop (0 of 5 sent). If they agree afterwards, on the order-received page of a paid order, Meta for WooCommerce handles it as usual. If they agree only while the order is still unpaid and never come back after paying, the purchase is not reported. If they withdraw consent and the payment is then confirmed in their own browser, nothing is sent.
- **Payment links.** If somebody else pays through the payment link, their consent and Meta IDs do not replace those of the customer who ordered. If the person paying has declined tracking, nothing is sent.
- **When in doubt, it does not send.** A few paid orders can go unreported: a customer who declined at checkout and agrees only when paying later through the payment link in a new session, or a site that treats a missing consent cookie as a refusal when the payment provider sends the customer back without it.
- **Staff marking an order paid.** Meta for WooCommerce skips requests from staff, to keep their browsing out of the data. Here the purchase was made by the customer, so it is sent, with the customer's details. Orders that staff create themselves are still not sent.
- **Stored on the order while it is unpaid:** `_fbp`, `_fbc`, the checkout page address without tracking parameters, and a yes/no marker. IP address and browser are read from the order, where WooCommerce already keeps them, and stored only if missing there. The details are deleted once the event is handed over, when the order is cancelled, fails or is refunded, or after 30 days. The marker stays on cancelled and failed orders because a late payment can revive them; it identifies nobody. In that case the purchase is sent without `_fbp` and `_fbc`.
- **Old order pages.** If an order was paid more than two days ago and Meta for WooCommerce has marked its server event as sent, a first visit to its page does not add a browser event. Meta only removes duplicates [within 48 hours](https://developers.facebook.com/docs/marketing-api/conversions-api/deduplicate-pixel-and-server-events).
- The add-on makes no network requests of its own.

To report bank transfers when they are ordered, as before:

```php
add_filter( 'poomw_paid_statuses', function ( $statuses ) {
	$statuses[] = 'on-hold';
	return $statuses;
} );
```

## Retests for later versions

The table above covers the versions named there and no others. We do not run scheduled retests today. If you look after several shops and would want them, [this page shows what a monthly check would cover and its proposed price](https://tsukaeru-check.vercel.app/metaretest?utm_source=meta_readme). It is not on sale.

## Remove it when it is no longer needed

The problem is tracked in [#4036](https://github.com/meta/facebook-for-woocommerce/issues/4036). Once Meta for WooCommerce fixes it, delete this add-on.

License: GPL-2.0-or-later

# core45/coreshop-stripe-checkout

Stripe Checkout **one-time payments** for Coreshop (payment method ID 9, `PaymentMethodId::Stripe`).

## What is in scope, and what deliberately is not

| In this package | Stays in the host |
|---|---|
| `StripePaymentMethod` — creating the Checkout session | Cashier subscriptions: `HandleStripeSubscriptionWebhook`, `ProductSubscriptionService`, the `Subscription` model, saved cards, the dashboard |
| The three `checkout.session.*` webhook jobs | The `OrphanedStripeProducts` Filament page |
| `config/stripe-webhooks.php` and the `webhook/single_purchase` route | Wallet express checkout: `WalletPaymentController`, `WalletPaymentButton`, `resources/js/wallet-payment.js` |

Cashier owns its own tables, and the wallet flow is tied into the host's checkout code, so
neither is part of this package.

## Credentials

There are none in this package's config. It reads `config('cashier.*')`, because
Cashier stays in the host and a second copy of the same secret would be a liability
rather than a decoupling. That is a config read, not a code dependency.

Concretely, that means the Stripe API keys live in the host's Cashier config
(`config/cashier.php`, or Cashier's own defaults when unpublished), which reads
`STRIPE_KEY` and `STRIPE_SECRET` from the host's `.env`. Use test-mode keys
(`sk_test_...`) for sandbox work and live keys only in production. This package does not add or
read its own API-key env vars.

## Installation

```bash
composer require core45/coreshop-stripe-checkout
php artisan vendor:publish --tag=stripe-checkout-config   # only publishes config/stripe-checkout.php
php artisan shield:generate                                # this package ships no Filament resources yet
php artisan filament:optimize-clear                        # if this environment caches panel components
```

Only `config/stripe-checkout.php` is publishable. `config/stripe-webhooks.php` is
merged via `mergeConfigFrom()`, not published — override its values through env vars
instead.

Per `composer.json`, this package's own requirements are `core45/coreshop-payments-core`,
`filament/filament`, `spatie/laravel-stripe-webhooks` and `stripe/stripe-php` (plus
`illuminate/*`). `laravel/cashier` is **not** a composer dependency of this package — it
reads Cashier's config array at runtime (`config('cashier.secret')` in
`StripePaymentMethod`) and assumes Cashier is already installed and configured in the
host, which is how credentials stay out of this package (see Credentials above).

```dotenv
STRIPE_KEY=
STRIPE_SECRET=
STRIPE_CHECKOUT_ENABLED=false
STRIPE_CHECKOUT_SHOW_ON_FRONTEND=true
STRIPE_WALLET_EXPRESS_CHECKOUT=true
STRIPE_SINGLE_PURCHESE_WEBHOOK_SECRET=
STRIPE_SIGNATURE_VERIFY=true
STRIPE_WEBHOOK_CONNECTION=
STRIPE_WEBHOOK_QUEUE=
```

`STRIPE_KEY` / `STRIPE_SECRET` are Cashier's, not this package's — see Credentials
above. Of the two, this package's own code only reads `config('cashier.secret')`
(`STRIPE_SECRET`); `STRIPE_KEY` is listed because Cashier itself needs both.

### Verifying the install

- `php artisan route:list --path=webhook` shows `webhook/single_purchase`.
- Send a test event from the Stripe CLI or dashboard to that endpoint and confirm a row
  appears in the `webhook_calls` table (`spatie/laravel-webhook-client`'s table).
- With `STRIPE_WEBHOOK_QUEUE` / `STRIPE_WEBHOOK_CONNECTION` set, a worker must be running
  against that connection/queue or the webhook job is stored but never processed.
- The job handlers log with a `Stripe webhook:` prefix (e.g. `Stripe webhook: Order
  marked as paid`) — grep for it to confirm a job actually ran, not just that the call
  was stored.

## How a payment flows

1. `StripePaymentMethod::processPayment()` builds one Checkout line item per
   `normalItems` row of the order (`item_name`, `unit_price` in minor units, `quantity`,
   lower-cased item currency; every item must carry a currency) and creates a Checkout session in
   `payment` mode with `client_reference_id` = order UUID, `customer_email`, the
   application locale, and `metadata` `order_id` / `user_id` (0 for guests).
2. Voucher and loyalty-point discounts already included in `orders.total` are sent as a
   one-time Stripe coupon (`amount_off`), so the customer is not charged twice.
3. The session's `payment_intent` is stored in `orders.payment_intent_id` and the
   customer is redirected to Stripe. `success_url` is the host's `payment.success` route
   plus `?session_id={CHECKOUT_SESSION_ID}`; `cancel_url` is `payment.cancel`.
4. Payment is confirmed only by the signed webhook, never by the success redirect. The
   three jobs find the order by `client_reference_id`, and `metadata.order_id` has to be the
   id of that order:
   - `checkout.session.completed`: if `payment_status` is `paid` runs `MarkOrderAsPaid`
     (gateway `stripe`: deducts stock, sends the payment-received notification, is
     idempotent). Any other status is logged as pending and left for the async events.
   - `checkout.session.async_payment_succeeded`: runs `MarkOrderAsPaid` the same way.
   - `checkout.session.async_payment_failed`: stores a failure statement on the order,
     fires `PaymentFailed` (the core listener releases the stock reservation) and adds
     an order history entry `payment_failed`. An order that is already paid is not changed.
   Missing session data, missing `client_reference_id` or an unknown order is logged and
   the job returns without changing anything. The Stripe session summary is saved in
   `orders.payment_gateway_statement` as JSON.

   A paid session also has to have the amount and currency that `processPayment()` asks for:
   the order lines minus the voucher and points discounts. A paid session that does not match,
   for example because the order was edited while the customer was paying, marks nothing paid.
   It is logged at `critical` level with the session and order ids: check it in the Stripe
   dashboard, then accept or refund it by hand.
5. Failures in session creation go through `handleError()`, which adds Stripe error
   details (HTTP status, code, decline code, request id) to the payment error log.

There is no refund support in this package.

### Payment method types

`config('stripe-checkout.methods')` defaults to `['card']` and is registered as the
`stripe_methods` setting of the registry. A host entry for ID 9 in
`config/payment-methods.php` overrides it, for example
`'stripe_methods' => ['card', 'klarna', 'p24']` (example values; each type must be
enabled in the Stripe account and supported for the order currency). The list is sent as
`payment_method_types`.

### Host duties

- Named routes `payment.success` and `payment.cancel`.
- An `App\Models\Order` with `uuid`, `contact_email`, `payment_intent_id`,
  `payment_gateway_statement`, a `normalItems` relation and `history()`.
- The CSRF exemption described under Routes, and a queue worker if webhook jobs are queued.
- Cashier installed and configured (see Credentials).

## Local testing

Use Stripe test keys and the Stripe CLI: `stripe listen --forward-to
https://<your-host>/webhook/single_purchase` prints a signing secret for that session;
put it in `STRIPE_SINGLE_PURCHESE_WEBHOOK_SECRET`. `stripe trigger
checkout.session.completed` sends a synthetic event that has no matching order, which
logs `Order not found` and proves routing and signature checks work.

## Troubleshooting

- Webhook returns 419: the CSRF exemption is missing (see Routes).
- Webhook returns 400/403: wrong `STRIPE_SINGLE_PURCHESE_WEBHOOK_SECRET` for that
  endpoint (each endpoint and each CLI listener has its own secret).
- Call stored in `webhook_calls` but order not paid: the queue worker is not running, or
  the log shows `Order not found`, `missing client_reference_id`, `was not opened for this
  order` or `does not match the order`.
- Payment shows pending: the method is asynchronous; the order is confirmed by
  `checkout.session.async_payment_succeeded`, so that event must be enabled.

## Privacy

Sent to Stripe: item names, prices and quantities, the customer's contact email, the
order UUID and id, the user id (0 for guests) and the locale. The webhook payload's
customer email is copied into `payment_gateway_statement`.

## Stripe dashboard setup

- Register the endpoint `https://<your-domain>/webhook/single_purchase`. The URI is
  fixed — registered unconditionally in `StripeCheckoutServiceProvider::boot()`, see
  Routes below.
- Enable exactly these three events on that endpoint, matching the `jobs` map in
  `config/stripe-webhooks.php`:
  - `checkout.session.completed`
  - `checkout.session.async_payment_succeeded`
  - `checkout.session.async_payment_failed`
- Copy the endpoint's signing secret into `STRIPE_SINGLE_PURCHESE_WEBHOOK_SECRET` (Stripe
  Dashboard → Webhooks → Your endpoint → Signing secret). The misspelling in that
  variable name is deliberate, preserved from the host's existing variable so deployments
  keep working.
- Confirm in the current dashboard: the exact navigation path for registering an
  endpoint and selecting its events — Stripe's dashboard layout is not something this
  repo can verify.

## The return seam

Stripe appends `?session_id={CHECKOUT_SESSION_ID}` to its success URL, and turning that
into an order requires calling Stripe. The lookup is
`StripePaymentMethod::resolveOrderFromReturn()`, so the host carries no Stripe-specific
return code. The shared return controller
asks `PaymentMethodRegistry::resolveOrderFromReturn()`, which asks each active method in
turn and takes the first non-null answer. Methods that cannot identify a return request
inherit the base class's `null` and never shadow one that can.

## Routes

`Route::stripeWebhooks('webhook/single_purchase')` is registered **unconditionally** in
`boot()`. Gating a webhook route behind a config flag means a cached route table will not
contain it after the flag is flipped on, and the gateway then silently fails to confirm
payments. Gate the *method* via the registry's `active` flag instead.

The CSRF exemption for `/webhook/single_purchase` stays in the host's
`bootstrap/app.php`: that except-list is built inside the `withMiddleware` closure and a
package cannot append to it. A host that lacks this entry must add `'/webhook/single_purchase'` to that except-list, or every webhook
delivery is rejected by CSRF validation before it reaches the package.

## Configuration

`STRIPE_CHECKOUT_ENABLED`, `STRIPE_CHECKOUT_SHOW_ON_FRONTEND`,
`STRIPE_WALLET_EXPRESS_CHECKOUT`, and `STRIPE_SINGLE_PURCHESE_WEBHOOK_SECRET` (the
existing, misspelled host variable name is preserved so deployments keep working).

`config/stripe-webhooks.php` also reads:

- `STRIPE_SIGNATURE_VERIFY` (default `true`) — when disabled, incoming webhooks are
  processed without verifying the Stripe signature. Convenient for local development
  only; leaving it off in production means anyone can POST a fake payment confirmation
  to `/webhook/single_purchase`.
- `STRIPE_WEBHOOK_CONNECTION` / `STRIPE_WEBHOOK_QUEUE` — the queue connection and queue
  name webhook jobs (`HandleCheckoutSessionCompleted` and friends) are dispatched to.
  Both require a worker running against that connection/queue, or dispatched jobs sit
  unprocessed.

## License

BSD-2-Clause. See `LICENSE`.

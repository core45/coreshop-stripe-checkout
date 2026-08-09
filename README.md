# core45/coreshop-stripe-checkout

Stripe Checkout **one-time payments** for Coreshop (payment method ID 9).

## What is in scope, and what deliberately is not

| In this package | Stays in the host |
|---|---|
| `StripePaymentMethod` — creating the Checkout session | Cashier subscriptions: `HandleStripeSubscriptionWebhook`, `ProductSubscriptionService`, the `Subscription` model, saved cards, the dashboard |
| The three `checkout.session.*` webhook jobs | The `OrphanedStripeProducts` Filament page |
| `config/stripe-webhooks.php` and the `webhook/single_purchase` route | Wallet express checkout: `WalletPaymentController`, `WalletPaymentButton`, `resources/js/wallet-payment.js` |

Cashier owns its tables, and the wallet flow is welded into the checkout DTOs and
`OrderCreator`. Splitting either would be a much larger change than this plan, and it
buys nothing today.

## Credentials

There are none in this package's config. It reads `config('cashier.*')`, because
Cashier stays in the host and a second copy of the same secret would be a liability
rather than a decoupling. That is a config read, not a code dependency.

Concretely, that means the Stripe API keys live in the host's Cashier config
(`vendor/laravel/cashier/config/cashier.php`, unpublished in this app), which reads
`STRIPE_KEY` and `STRIPE_SECRET` from the host's `.env`. This package does not add or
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
into an order requires calling Stripe. That lookup used to be a private method on the
host's `PaymentController`, which meant the monolith retained Stripe-specific code and
this package could never be removed cleanly.

It is now `StripePaymentMethod::resolveOrderFromReturn()`. The shared return controller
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
package cannot append to it. Verified present in this repo at
`bootstrap/app.php`'s `validateCsrfTokens(except: [...])` call. A fresh host that lacks
this entry must add `'/webhook/single_purchase'` to that except-list, or every webhook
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

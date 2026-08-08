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
package cannot append to it.

## Configuration

`STRIPE_CHECKOUT_ENABLED`, `STRIPE_CHECKOUT_SHOW_ON_FRONTEND`,
`STRIPE_WALLET_EXPRESS_CHECKOUT`, and `STRIPE_SINGLE_PURCHESE_WEBHOOK_SECRET` (the
existing, misspelled host variable name is preserved so deployments keep working).

## License

BSD-2-Clause. See `LICENSE`.

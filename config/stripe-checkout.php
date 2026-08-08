<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Stripe Checkout (one-time payments)
|--------------------------------------------------------------------------
|
| Credentials are NOT here. This package reads config('cashier.*'), because
| Cashier stays in the host — it owns the subscription tables — and a second
| copy of the same secret would be a liability rather than a decoupling.
|
| Subscriptions, saved cards and the wallet express-checkout flow all remain in
| the host by design. Only one-time Stripe Checkout lives in this package.
|
*/

return [

    'active' => env('STRIPE_CHECKOUT_ENABLED', false),

    'show_on_frontend' => env('STRIPE_CHECKOUT_SHOW_ON_FRONTEND', true),

    /*
    | Stripe Checkout payment method types. 'card' is always a safe fallback.
    | See https://docs.stripe.com/payments/payment-methods/overview
    */
    'methods' => ['card'],

    /*
    | Whether the Apple Pay / Google Pay express-checkout button is offered.
    | The button itself is implemented in the host, so this flag only advertises it.
    */
    'wallet_express_checkout' => env('STRIPE_WALLET_EXPRESS_CHECKOUT', true),

];

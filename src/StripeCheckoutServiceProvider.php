<?php

declare(strict_types=1);

namespace Core45\StripeCheckout;

use Core45\Payments\Enums\PaymentMethodId;
use Core45\Payments\PaymentMethodRegistry;
use Core45\StripeCheckout\Filament\StripeCheckoutPlugin;
use Filament\Panel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class StripeCheckoutServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/stripe-checkout.php', 'stripe-checkout');
        $this->mergeConfigFrom(__DIR__.'/../config/stripe-webhooks.php', 'stripe-webhooks');

        // register(), not boot(): Filament builds its panels during
        // FilamentServiceProvider::boot(), and Laravel runs every provider's register()
        // before any boot(), so this is the only ordering guaranteed to run before the
        // panel's components are read.
        Panel::configureUsing(function (Panel $panel): void {
            if ($panel->getId() === config('payments-core.panel_id', 'admin')) {
                $panel->plugin(StripeCheckoutPlugin::make());
            }
        });
    }

    public function boot(): void
    {
        // extend() MUST run in boot(), not register(). The registry singleton is bound
        // by PaymentsCoreServiceProvider::register(), and Laravel loads discovered
        // providers in alphabetical order by class name — resolving the registry from a
        // package that sorts before Core45\Payments builds a throwaway instance that is
        // later replaced by the real singleton, and the gateway silently vanishes from
        // checkout. Core45\StripeCheckout happens to sort after today, but relying on
        // that would make a future rename break payments with no error.
        $this->app->make(PaymentMethodRegistry::class)->extend(
            PaymentMethodId::Stripe->value,
            StripePaymentMethod::class,
            [
                'active' => (bool) config('stripe-checkout.active'),
                'show_on_frontend' => (bool) config('stripe-checkout.show_on_frontend'),
                'pos' => false,
                'wallet_express_checkout' => (bool) config('stripe-checkout.wallet_express_checkout'),
                'stripe_methods' => config('stripe-checkout.methods', ['card']),
            ],
        );

        $this->publishes([
            __DIR__.'/../config/stripe-checkout.php' => config_path('stripe-checkout.php'),
        ], 'stripe-checkout-config');

        // Registered unconditionally. Gating a webhook route on a config flag means a
        // cached route table will not contain it after the flag is flipped on, and the
        // gateway then silently fails to confirm payments. Gate the METHOD, not the ROUTE.
        //
        // Route::stripeWebhooks() is the macro spatie/laravel-stripe-webhooks registers.
        // The URI is kept byte-identical to the host's previous registration so the
        // endpoint configured in the Stripe dashboard keeps working. The matching CSRF
        // exemption for '/webhook/single_purchase' stays in the host's bootstrap/app.php:
        // a package cannot append to the validateCsrfTokens(except:) list, which is built
        // inside the withMiddleware closure.
        Route::stripeWebhooks('webhook/single_purchase');
    }
}

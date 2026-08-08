<?php

declare(strict_types=1);

namespace Core45\StripeCheckout\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Registers this gateway's admin surface into a Filament panel.
 *
 * Currently a placeholder: the Stripe-specific admin screens that exist
 * (OrphanedStripeProducts and the subscription views) belong to Cashier
 * subscriptions, which stay in the host. The plugin exists so the package has the
 * standard registration point when a Stripe Checkout settings or log resource is
 * added, and so `composer remove` remains the whole uninstall.
 */
final class StripeCheckoutPlugin implements Plugin
{
    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return 'coreshop-stripe-checkout';
    }

    public function register(Panel $panel): void
    {
        //
    }

    public function boot(Panel $panel): void
    {
        //
    }
}

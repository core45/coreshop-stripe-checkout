<?php

declare(strict_types=1);

namespace Core45\StripeCheckout\Jobs;

use App\Models\Order;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Core45\StripeCheckout\StripePaymentMethod;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Spatie\WebhookClient\Models\WebhookCall;

/**
 * Handle checkout.session.async_payment_succeeded webhook from Stripe.
 *
 * This job is triggered when an async payment method (bank transfer, SEPA, etc.)
 * successfully completes after the customer left the checkout session.
 */
class HandleAsyncPaymentSucceeded implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public WebhookCall $webhookCall
    ) {}

    public function handle(): void
    {
        $payload = $this->webhookCall->payload;

        $session = $payload['data']['object'] ?? null;

        if (!$session) {
            Log::warning('Stripe webhook: async_payment_succeeded missing session data', [
                'webhook_id' => $this->webhookCall->id,
            ]);

            return;
        }

        $orderUuid = $session['client_reference_id'] ?? null;

        if (!$orderUuid) {
            Log::warning('Stripe webhook: async_payment_succeeded missing client_reference_id', [
                'webhook_id' => $this->webhookCall->id,
                'session_id' => $session['id'] ?? 'unknown',
            ]);

            return;
        }

        $order = Order::where('uuid', $orderUuid)->first();

        if (!$order) {
            Log::error('Stripe webhook: Order not found for async payment', [
                'webhook_id' => $this->webhookCall->id,
                'order_uuid' => $orderUuid,
                'session_id' => $session['id'] ?? 'unknown',
            ]);

            return;
        }

        $stripeMethod = app(StripePaymentMethod::class);

        if (!$stripeMethod->isSessionOf($order, $session)) {
            Log::critical('Stripe webhook: checkout session of an async payment was not opened for this order, order not changed', [
                'webhook_id' => $this->webhookCall->id,
                'order_id' => $order->id,
                'order_uuid' => $order->uuid,
                'session_id' => $session['id'] ?? 'unknown',
            ]);

            return;
        }

        // Not for a paid order: its lines may have been edited since, and Stripe repeats events.
        if (!$order->paid && !$stripeMethod->isAmountOf($order, $session)) {
            Log::critical('Stripe webhook: paid amount or currency of an async payment does not match the order, not marked paid', [
                'webhook_id' => $this->webhookCall->id,
                'order_id' => $order->id,
                'order_uuid' => $order->uuid,
                'session_id' => $session['id'] ?? 'unknown',
                'payment_intent' => $session['payment_intent'] ?? null,
                'amount_total' => $session['amount_total'] ?? null,
                'currency' => $session['currency'] ?? null,
            ]);

            return;
        }

        $statementData = json_encode([
            'stripe_session_id' => $session['id'] ?? null,
            'payment_intent' => $session['payment_intent'] ?? null,
            'amount_total' => $session['amount_total'] ?? null,
            'currency' => $session['currency'] ?? null,
            'payment_status' => 'paid',
            'payment_type' => 'async',
            'customer_email' => $session['customer_details']['email'] ?? null,
            'confirmed_at' => now()->toIso8601String(),
        ]);

        // The idempotency guard, stock deduction and status decision that used to live
        // here are all inside MarkOrderAsPaid now, shared with every other gateway.
        // Async Stripe orders also gain the payment-received notification, which this
        // path never sent.
        $confirmed = app(MarkOrderAsPaid::class)->handle($order, 'stripe', [
            'payment_gateway_statement' => $statementData !== false ? $statementData : null,
        ]);

        if (!$confirmed) {
            Log::info('Stripe webhook: Order already marked as paid (async)', [
                'order_uuid' => $order->uuid,
            ]);

            return;
        }

        Log::info('Stripe webhook: Async payment succeeded, order marked as paid', [
            'order_uuid' => $order->uuid,
            'status' => $order->status_id->label(),
        ]);
    }
}

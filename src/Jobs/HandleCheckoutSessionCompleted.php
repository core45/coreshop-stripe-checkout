<?php

declare(strict_types=1);

namespace Core45\StripeCheckout\Jobs;

use App\Models\Order;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Spatie\WebhookClient\Models\WebhookCall;

/**
 * Handle checkout.session.completed webhook from Stripe.
 *
 * This job is triggered when a customer successfully completes
 * a Stripe Checkout session for a one-time payment.
 */
class HandleCheckoutSessionCompleted implements ShouldQueue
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
            Log::warning('Stripe webhook: checkout.session.completed missing session data', [
                'webhook_id' => $this->webhookCall->id,
            ]);

            return;
        }

        // Get order UUID from client_reference_id (set during checkout session creation)
        $orderUuid = $session['client_reference_id'] ?? null;

        if (!$orderUuid) {
            Log::warning('Stripe webhook: checkout.session.completed missing client_reference_id', [
                'webhook_id' => $this->webhookCall->id,
                'session_id' => $session['id'] ?? 'unknown',
            ]);

            return;
        }

        $order = Order::where('uuid', $orderUuid)->first();

        if (!$order) {
            Log::error('Stripe webhook: Order not found for checkout session', [
                'webhook_id' => $this->webhookCall->id,
                'order_uuid' => $orderUuid,
                'session_id' => $session['id'] ?? 'unknown',
            ]);

            return;
        }

        // Check payment status - for instant payments, status will be 'paid'
        // For delayed payments (bank transfers, etc.), status will be 'unpaid'
        $paymentStatus = $session['payment_status'] ?? 'unpaid';

        if ($paymentStatus === 'paid') {
            $this->markOrderAsPaid($order, $session);
        } else {
            // Payment is pending (async payment method like bank transfer)
            Log::info('Stripe webhook: Payment pending for order', [
                'order_uuid' => $orderUuid,
                'payment_status' => $paymentStatus,
                'session_id' => $session['id'] ?? 'unknown',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function markOrderAsPaid(Order $order, array $session): void
    {
        $statementData = json_encode([
            'stripe_session_id' => $session['id'] ?? null,
            'payment_intent' => $session['payment_intent'] ?? null,
            'amount_total' => $session['amount_total'] ?? null,
            'currency' => $session['currency'] ?? null,
            'payment_status' => $session['payment_status'] ?? null,
            'customer_email' => $session['customer_details']['email'] ?? null,
            'confirmed_at' => now()->toIso8601String(),
        ]);

        // The idempotency guard and the status decision now live in the shared action.
        // Two deliberate changes come with it: this path now deducts stock (it never
        // did, which left the reservation held on every instant Stripe payment), and it
        // now sends the payment-received notification (Phase 1 §4.3(a)).
        $confirmed = app(MarkOrderAsPaid::class)->handle($order, 'stripe', [
            'payment_gateway_statement' => $statementData !== false ? $statementData : null,
        ]);

        if (!$confirmed) {
            Log::info('Stripe webhook: Order already marked as paid', [
                'order_uuid' => $order->uuid,
            ]);

            return;
        }

        Log::info('Stripe webhook: Order marked as paid', [
            'order_uuid' => $order->uuid,
            'status' => $order->status_id->label(),
        ]);
    }
}

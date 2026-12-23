<?php

declare(strict_types=1);

namespace Core45\StripeCheckout\Jobs;

use App\Models\Order;
use Core45\Payments\Events\PaymentFailed;
use Core45\StripeCheckout\StripePaymentMethod;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\WebhookClient\Models\WebhookCall;

/**
 * Handle checkout.session.async_payment_failed webhook from Stripe.
 *
 * This job is triggered when an async payment method (bank transfer, SEPA, etc.)
 * fails after the customer left the checkout session.
 */
class HandleAsyncPaymentFailed implements ShouldQueue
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
            Log::warning('Stripe webhook: async_payment_failed missing session data', [
                'webhook_id' => $this->webhookCall->id,
            ]);

            return;
        }

        $orderUuid = $session['client_reference_id'] ?? null;

        if (!$orderUuid) {
            Log::warning('Stripe webhook: async_payment_failed missing client_reference_id', [
                'webhook_id' => $this->webhookCall->id,
                'session_id' => $session['id'] ?? 'unknown',
            ]);

            return;
        }

        $order = Order::where('uuid', $orderUuid)->first();

        if (!$order) {
            Log::error('Stripe webhook: Order not found for failed async payment', [
                'webhook_id' => $this->webhookCall->id,
                'order_uuid' => $orderUuid,
                'session_id' => $session['id'] ?? 'unknown',
            ]);

            return;
        }

        if (!app(StripePaymentMethod::class)->isSessionOf($order, $session)) {
            Log::warning('Stripe webhook: failed checkout session was not opened for this order, order not changed', [
                'webhook_id' => $this->webhookCall->id,
                'order_id' => $order->id,
                'order_uuid' => $order->uuid,
                'session_id' => $session['id'] ?? 'unknown',
            ]);

            return;
        }

        // Log the failure details
        $statementData = json_encode([
            'stripe_session_id' => $session['id'] ?? null,
            'payment_intent' => $session['payment_intent'] ?? null,
            'payment_status' => 'failed',
            'payment_type' => 'async',
            'customer_email' => $session['customer_details']['email'] ?? null,
            'failed_at' => now()->toIso8601String(),
        ]);

        // Decides on the locked row, as MarkOrderAsPaid does: a payment can be recorded while this
        // job runs, and a failure changes nothing on a paid order.
        $failed = DB::transaction(function () use ($order, $statementData): ?Order {
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->first();

            if (!$locked || $locked->paid) {
                return null;
            }

            $locked->payment_gateway_statement = $statementData !== false ? $statementData : null;
            $locked->save();

            return $locked;
        });

        if (!$failed) {
            Log::info('Stripe webhook: failed checkout session of an order that is already paid, order not changed', [
                'order_uuid' => $order->uuid,
                'session_id' => $session['id'] ?? 'unknown',
            ]);

            return;
        }

        // Releasing the held stock reservation is the core listener's job now, shared
        // with every other gateway's failure path. After the commit, because its listeners lock
        // the order and may queue jobs.
        event(new PaymentFailed($failed, 'stripe', 'async_payment_failed'));

        Log::warning('Stripe webhook: Async payment failed for order', [
            'order_uuid' => $failed->uuid,
            'session_id' => $session['id'] ?? 'unknown',
        ]);

        // Add history entry
        $failed->history()->create([
            'event' => 'payment_failed',
            'details' => __('Async payment failed. Customer may need to retry payment.'),
            'user_id' => null,
            'client_notified' => true,
        ]);

    }
}

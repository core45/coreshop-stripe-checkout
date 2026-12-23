<?php

declare(strict_types=1);

namespace Core45\StripeCheckout;

use App\Models\Order;
use App\Models\OrderItem;
use Core45\Payments\AbstractPaymentMethod;
use Core45\Payments\Contracts\ProcessablePaymentMethodInterface;
use Core45\Payments\Enums\PaymentMethodId;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Exception\ApiErrorException as StripeApiErrorException;
use Stripe\StripeClient;

/**
 * Stripe payment method.
 *
 * International payment gateway supporting multiple payment methods
 * including cards, Klarna, PayPal, Sofort, and P24 through Stripe Checkout.
 */
final class StripePaymentMethod extends AbstractPaymentMethod implements ProcessablePaymentMethodInterface
{
    public function getId(): int
    {
        return PaymentMethodId::Stripe->value;
    }

    public function getName(): string
    {
        return __('On-line by Stripe');
    }

    public function getRemarks(): string
    {
        return __('Pay with Stripe by credit card or Apple Pay, Klarna etc.');
    }

    public function isOnline(): bool
    {
        return true;
    }

    public function requiresExternalRedirect(): bool
    {
        return true;
    }

    /**
     * The Stripe Checkout payment method types to offer.
     *
     * Read through the registry's merged settings rather than straight from
     * config('payment-methods.…'), so the package's own default applies when the host
     * has no entry for this ID, and a host entry still overrides it per key.
     *
     * @return array<string>
     */
    public function getMethods(): array
    {
        /** @var array<string> $methods */
        $methods = $this->getConfig()['stripe_methods'] ?? ['card'];

        return $methods;
    }

    public function processPayment(Order $order): RedirectResponse
    {
        try {
            $stripe = new StripeClient(config('cashier.secret'));

            $order->load('normalItems');

            $orderedProducts = [];
            $itemCurrency = 'eur';
            /** @var OrderItem $item */
            foreach ($order->normalItems as $item) {
                $itemCurrency = strtolower((string) $item->currency);
                $orderedProducts[] = [
                    'price_data' => [
                        'currency' => $itemCurrency,
                        'product_data' => [
                            'name' => (string) $item->item_name,
                            'description' => Str::words((string) $item->item_name, 20),
                        ],
                        'unit_amount' => (int) $item->unit_price,
                    ],
                    'quantity' => (int) $item->quantity,
                ];
            }

            $sessionParams = [
                'payment_method_types' => $this->getMethods(),
                'customer_email' => $order->contact_email,
                'client_reference_id' => $order->uuid,
                'metadata' => [
                    'order_id' => $order->id,
                    'user_id' => auth()->id() ?? 0,
                ],
                'locale' => app()->getLocale(),
                'line_items' => [$orderedProducts],
                'mode' => 'payment',
                'success_url' => route('payment.success').'?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => route('payment.cancel'),
            ];

            // The line items are full-price order items, so every discount already in
            // orders.total must reach Stripe as the coupon, or the customer pays it twice.
            $discountAmount = $this->getVoucherDiscount($order) + $this->getLoyaltyPointsDiscount($order);
            if ($discountAmount > 0) {
                $coupon = $stripe->coupons->create([
                    'amount_off' => $discountAmount,
                    'currency' => $itemCurrency,
                    'duration' => 'once',
                    'name' => $this->getCouponName($order),
                ]);
                $sessionParams['discounts'] = [['coupon' => $coupon->id]];
            }

            $stripeSession = $stripe->checkout->sessions->create($sessionParams);

            $order->payment_intent_id = $stripeSession->payment_intent;
            $order->save();

            return new RedirectResponse($stripeSession->url);
        } catch (\Exception $e) {
            return $this->handleError($e, 'StripePaymentMethod->processPayment', $order);
        }
    }

    /**
     * Identify a customer returning from Stripe Checkout.
     *
     * Stripe appends `?session_id={CHECKOUT_SESSION_ID}` to the success URL, and the
     * order reference is only obtainable by asking Stripe what that session was for.
     * The shared return controller asks the registry, and the registry asks each
     * active method in turn, so the host carries no Stripe-specific return code.
     *
     * Reading config('cashier.secret') is a config read, not a code dependency: Cashier
     * stays in the host because it owns its subscription tables.
     */
    public function resolveOrderFromReturn(Request $request): ?Order
    {
        $sessionId = $request->query('session_id');

        if (!is_string($sessionId) || $sessionId === '') {
            return null;
        }

        try {
            $stripe = new StripeClient(config('cashier.secret'));
            $session = $stripe->checkout->sessions->retrieve($sessionId);
        } catch (\Exception $e) {
            Log::warning('Failed to retrieve Stripe session', [
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (!$session->client_reference_id) {
            return null;
        }

        $order = Order::query()->where('uuid', $session->client_reference_id)->first();

        if ($order && !$this->isSessionOf($order, $session->toArray())) {
            Log::warning('Stripe return: the checkout session was not opened for this order', [
                'session_id' => $sessionId,
                'order_id' => $order->id,
            ]);

            return null;
        }

        return $order;
    }

    /**
     * Whether processPayment() opened this Checkout session for the order.
     *
     * The order is looked up by `client_reference_id`, and `metadata.order_id` has to name the
     * same order. Every session of processPayment() carries both.
     *
     * @param  array<string, mixed>  $session
     */
    public function isSessionOf(Order $order, array $session): bool
    {
        $orderId = $session['metadata']['order_id'] ?? null;

        return is_scalar($orderId) && (string) $orderId === (string) $order->getKey();
    }

    /**
     * Whether a Checkout session asks for the amount that processPayment() asks for this order.
     *
     * Compared with the order lines and discounts, not with orders.total, because these are what
     * the customer is charged for: in a shop with net prices the lines carry no tax. Both sides
     * are in the unit that `unit_amount` was sent in, so every currency compares the same way.
     *
     * @param  array<string, mixed>  $session
     */
    public function isAmountOf(Order $order, array $session): bool
    {
        // With Adaptive Pricing, API versions before 2025-03-31 put the currency of the customer
        // in the session, and the currency of the shop in this field.
        $conversion = $session['currency_conversion'] ?? null;
        $amount = $conversion['amount_total'] ?? $session['amount_total'] ?? null;
        $currency = $conversion['source_currency'] ?? $session['currency'] ?? null;

        return is_int($amount)
            && $amount === $this->getChargedAmount($order)
            && is_string($currency)
            && strtolower($currency) === strtolower((string) $order->normalItems->last()?->currency);
    }

    private function getChargedAmount(Order $order): int
    {
        $amount = 0;

        /** @var OrderItem $item */
        foreach ($order->normalItems as $item) {
            $amount += (int) $item->unit_price * (int) $item->quantity;
        }

        return max(0, $amount - $this->getVoucherDiscount($order) - $this->getLoyaltyPointsDiscount($order));
    }

    /**
     * Extract Stripe-specific error details for the payment error log.
     *
     * Previously inlined in AbstractPaymentMethod::handleError(), which forced
     * the shared base class to import stripe/stripe-php. The array shape is
     * unchanged so existing log consumers keep working.
     *
     * @return array<string, mixed>
     */
    protected function extractGatewayErrorData(\Exception $e): array
    {
        if (!$e instanceof StripeApiErrorException) {
            return [];
        }

        $stripeError = $e->getError();

        return [
            'stripe' => [
                'http_status' => $e->getHttpStatus(),
                'stripe_code' => $stripeError?->code,
                'decline_code' => $stripeError?->decline_code,
                'error_type' => $stripeError?->type,
                'error_message' => $stripeError?->message,
                'param' => $stripeError?->param,
                'request_id' => $e->getRequestId(),
            ],
        ];
    }

    /**
     * The Stripe coupon name shown at checkout for the discount(s) actually applied: the
     * voucher's own name, the translated "Loyalty points" label, or both combined when the
     * order used a voucher and points together - each is Str::limit()'d to Stripe's max coupon
     * name length exactly as before.
     */
    private function getCouponName(Order $order): string
    {
        $voucherName = is_array($order->discount) ? ($order->discount['voucher']['name'] ?? null) : null;
        $hasVoucherName = is_string($voucherName) && $voucherName !== '';
        $hasLoyaltyPoints = $this->getLoyaltyPointsDiscount($order) > 0;

        $name = match (true) {
            $hasVoucherName && $hasLoyaltyPoints => $voucherName.' + '.__('Loyalty points'),
            $hasVoucherName => $voucherName,
            default => __('Loyalty points'),
        };

        return Str::limit($name, 40, '');
    }

    private function getVoucherDiscount(Order $order): int
    {
        if (!is_array($order->discount)) {
            return 0;
        }

        return (int) ($order->discount['voucherDiscount'] ?? 0);
    }

    private function getLoyaltyPointsDiscount(Order $order): int
    {
        if (!is_array($order->discount)) {
            return 0;
        }

        return (int) ($order->discount['loyaltyPointsDiscount'] ?? 0);
    }
}

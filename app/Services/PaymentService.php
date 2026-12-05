<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Models\Credit;
use App\Models\Package;
use App\Models\PaymentOrder;
use App\Models\User;
use RuntimeException;

/**
 * Credit pack orders, independent of any payment provider: recording a
 * "Buy Now" click, granting credits exactly once when an order is paid, and
 * recording a failed one. A provider's checkout and webhook call into
 * confirmOrder() and failOrder(); none is connected at the moment (see
 * PaymentController::checkout()).
 *
 * The order's own reference and the provider's payment reference live in
 * the payment_orders.cf_order_id and cf_payment_id columns (named after an
 * earlier provider; kept to avoid a schema change).
 */
final class PaymentService
{
    /**
     * Records a "Buy Now" click as a `started` order, so the admin Orders
     * page shows people who looked at paying but never went on to pay.
     * Clicking again within half an hour reuses the same order and doesn't
     * email the admin twice.
     *
     * @return array<string, mixed> the payment_orders row
     */
    public function startOrder(int $userId, int $packageId): array
    {
        $package = $this->activePackage($packageId);
        $existing = PaymentOrder::findRecentStarted($userId, $packageId);

        if ($existing !== null) {
            return $existing;
        }

        $orderRowId = (int) PaymentOrder::create([
            'user_id' => $userId,
            'package_id' => $packageId,
            'cf_order_id' => self::newOrderReference(),
            'amount_inr' => $package['price_inr'],
            'credits' => $package['credits'],
            'status' => PaymentOrder::STATUS_STARTED,
        ]);

        $order = PaymentOrder::find($orderRowId) ?? [];
        $buyer = User::find($userId);
        AdminNotifier::checkoutStarted($order, $buyer ?? [], $package['name'] ?? null);

        return $order;
    }

    /**
     * Creates the Dodo checkout for a pack and returns the URL to send the
     * buyer to. $startedOrderId is the order "Buy Now" recorded; it moves
     * on to `created`. Without one (or if it's not this user's, for this
     * pack, still `started`), a new order is recorded.
     *
     * The Dodo session id is kept in the order's payment-reference column
     * until the payment id replaces it, so an order can always be matched
     * back to Dodo (webhook, return page, admin recheck).
     *
     * @param array<string, mixed> $user a users row
     */
    public function createCheckout(array $user, int $packageId, ?int $startedOrderId): string
    {
        $package = $this->activePackage($packageId);
        $productId = trim((string) ($package['dodo_product_id'] ?? ''));

        if (!DodoPayments::configured() || $productId === '') {
            throw new RuntimeException('This pack can\'t be bought online yet. Please try again later.');
        }

        $userId = (int) $user['id'];
        $started = $startedOrderId !== null ? PaymentOrder::find($startedOrderId) : null;
        $order = [
            'amount_inr' => $package['price_inr'],
            'credits' => $package['credits'],
            'status' => PaymentOrder::STATUS_CREATED,
        ];

        if (
            $started !== null
            && (int) $started['user_id'] === $userId
            && (int) $started['package_id'] === $packageId
            && $started['status'] === PaymentOrder::STATUS_STARTED
        ) {
            $orderRowId = (int) $started['id'];
            $reference = (string) $started['cf_order_id'];
            PaymentOrder::update($orderRowId, $order);
        } else {
            $reference = self::newOrderReference();
            $orderRowId = (int) PaymentOrder::create($order + [
                'user_id' => $userId,
                'package_id' => $packageId,
                'cf_order_id' => $reference,
            ]);
        }

        $session = (new DodoPayments())->createCheckout(
            $productId,
            ['email' => (string) $user['email'], 'name' => (string) ($user['name'] ?? '')],
            base_url('payments/return'),
            base_url('pricing'),
            ['order_ref' => $reference, 'user_id' => $userId, 'package_id' => $packageId]
        );

        if ($session === null || empty($session['checkout_url']) || empty($session['session_id'])) {
            $this->failOrder($orderRowId, 'Dodo could not create the checkout (see the app log)');

            throw new RuntimeException('Could not start the payment. Please try again.');
        }

        PaymentOrder::setPaymentId($orderRowId, (string) $session['session_id']);

        return (string) $session['checkout_url'];
    }

    /**
     * Settles our order from a Dodo payment read back from Dodo's API (never
     * from what a webhook or browser claims): paid adds the credits once,
     * failed or cancelled marks it failed, anything else waits.
     *
     * @param array<string, mixed> $payment a Dodo payment (GET /payments/{id})
     * @return array<string, mixed>|null the order, after settling, or null if no order matches
     */
    public function settlePayment(array $payment): ?array
    {
        $order = $this->orderForPayment($payment);

        if ($order === null) {
            Logger::error('Dodo payment matches no order', [
                'payment_id' => $payment['payment_id'] ?? null,
                'checkout_session_id' => $payment['checkout_session_id'] ?? null,
            ]);

            return null;
        }

        $status = (string) ($payment['status'] ?? '');
        $paymentId = (string) ($payment['payment_id'] ?? '');

        // The phone number, if the buyer gave one on Dodo's checkout.
        $phone = trim((string) ($payment['customer']['phone_number'] ?? ''));

        if ($phone !== '' && empty($order['customer_phone'])) {
            PaymentOrder::update((int) $order['id'], ['customer_phone' => mb_substr($phone, 0, 20)]);
        }

        if ($status === 'succeeded') {
            if (!$this->paymentIsForOrder($payment, $order)) {
                Logger::error('Dodo payment is not for the pack this order was for', [
                    'payment_id' => $paymentId,
                    'payment_order_id' => $order['id'],
                ]);

                return $order;
            }

            $this->confirmOrder($order, $paymentId);
        } elseif (in_array($status, ['failed', 'cancelled'], true)) {
            $reason = 'Payment ' . $status;
            $detail = trim((string) ($payment['error_message'] ?? ''));

            $this->failOrder((int) $order['id'], $detail !== '' ? $reason . ': ' . $detail : $reason);
        }

        return PaymentOrder::find((int) $order['id']) ?? $order;
    }

    /**
     * "Check with Dodo" on the admin Orders page: asks Dodo about an order
     * that was never confirmed and settles it.
     *
     * @param array<string, mixed> $order
     * @return string what Dodo said, for the admin
     */
    public function recheckOrder(array $order): string
    {
        $reference = (string) ($order['cf_payment_id'] ?? '');
        $dodo = new DodoPayments();
        $paymentId = str_starts_with($reference, 'pay_') ? $reference : null;

        if ($paymentId === null && str_starts_with($reference, 'cks_')) {
            $session = $dodo->getCheckout($reference);
            $paymentId = is_array($session) && !empty($session['payment_id']) ? (string) $session['payment_id'] : null;

            if ($paymentId === null) {
                return 'No payment has been made on this checkout yet.';
            }
        }

        if ($paymentId === null) {
            return 'This order never reached Dodo\'s checkout.';
        }

        $payment = $dodo->getPayment($paymentId);

        if ($payment === null) {
            return 'Dodo did not answer. Check the app log.';
        }

        $this->settlePayment($payment);

        return 'Dodo says the payment is ' . ($payment['status'] ?? 'unknown') . '.';
    }

    /**
     * @param array<string, mixed> $payment
     * @return array<string, mixed>|null
     */
    private function orderForPayment(array $payment): ?array
    {
        $reference = $payment['metadata']['order_ref'] ?? null;

        if (is_string($reference) && $reference !== '') {
            $order = PaymentOrder::findByReference($reference);

            if ($order !== null) {
                return $order;
            }
        }

        foreach (['checkout_session_id', 'payment_id'] as $key) {
            if (!empty($payment[$key])) {
                $order = PaymentOrder::findByPaymentReference((string) $payment[$key]);

                if ($order !== null) {
                    return $order;
                }
            }
        }

        return null;
    }

    /**
     * The payment must be for the Dodo product of the pack the order was
     * for, so a cheaper product can't be passed off as a bigger pack.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $order
     */
    private function paymentIsForOrder(array $payment, array $order): bool
    {
        $package = Package::find((int) $order['package_id']);
        $productId = trim((string) ($package['dodo_product_id'] ?? ''));

        foreach ((array) ($payment['product_cart'] ?? []) as $item) {
            if (is_array($item) && ($item['product_id'] ?? null) === $productId && $productId !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The single idempotent "mark paid + grant credits" path, for a
     * provider's webhook and its return-page check alike: whichever arrives
     * first grants the credits, and the other does nothing.
     *
     * @param array<string, mixed> $order
     */
    public function confirmOrder(array $order, string $paymentReference): void
    {
        if (!PaymentOrder::markPaid((int) $order['id'], $paymentReference)) {
            // Already paid — backfill the payment reference if this call has
            // one and the stored order doesn't, but never re-grant credits.
            $current = PaymentOrder::find((int) $order['id']);

            if ($paymentReference !== '' && $current !== null && empty($current['cf_payment_id'])) {
                PaymentOrder::setPaymentId((int) $order['id'], $paymentReference);
            }

            return;
        }

        Credit::grant(
            (int) $order['user_id'],
            (int) $order['credits'],
            Credit::REASON_PURCHASE,
            null,
            (int) $order['id']
        );

        Logger::info('Credits granted for purchase', [
            'payment_order_id' => $order['id'],
            'user_id' => $order['user_id'],
            'credits' => $order['credits'],
        ]);

        $buyer = User::find((int) $order['user_id']);
        $package = isset($order['package_id']) ? Package::find((int) $order['package_id']) : null;
        AdminNotifier::purchaseCompleted($order, (string) ($buyer['email'] ?? 'unknown'), $package['name'] ?? null);
    }

    /**
     * Marks a `created` order failed and emails the admin — once, however
     * many times the provider reports it.
     */
    public function failOrder(int $orderRowId, string $reason): void
    {
        if (!PaymentOrder::markFailed($orderRowId)) {
            return;
        }

        Logger::info('Payment order failed', ['payment_order_id' => $orderRowId, 'reason' => $reason]);

        $order = PaymentOrder::find($orderRowId) ?? ['id' => $orderRowId];
        $buyer = isset($order['user_id']) ? User::find((int) $order['user_id']) : null;
        $package = isset($order['package_id']) ? Package::find((int) $order['package_id']) : null;
        AdminNotifier::purchaseFailed($order, $buyer ?? [], $package['name'] ?? null, $reason);
    }

    /**
     * @return array<string, mixed>
     */
    private function activePackage(int $packageId): array
    {
        $package = Package::find($packageId);

        if ($package === null || (int) $package['is_active'] !== 1) {
            throw new RuntimeException('That package is not available.');
        }

        return $package;
    }

    private static function newOrderReference(): string
    {
        return 'ord_' . bin2hex(random_bytes(8));
    }
}

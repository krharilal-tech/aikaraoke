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

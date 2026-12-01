<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Sanitizer;
use App\Models\Setting;
use App\Services\PaymentService;
use RuntimeException;
use Throwable;

final class PaymentController extends Controller
{
    private PaymentService $paymentService;

    public function __construct()
    {
        $this->paymentService = new PaymentService();
    }

    /**
     * Called via AJAX when the user clicks "Buy Now" on the Pricing page:
     * records the attempt (admin Orders page, plus an admin email) before
     * they've entered anything, and returns its id for checkout() to use.
     */
    public function start(Request $request): void
    {
        $this->requireCsrf($request);
        $this->requirePaymentsEnabled();
        $this->rateLimit($request, 'payment_start', 20, 600);

        try {
            $order = $this->paymentService->startOrder(Auth::id(), Sanitizer::int($request->param('packageId')));
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Could not start the purchase. Please try again.';
            $this->json(['success' => false, 'message' => $message], 422);
        }

        $this->json(['success' => true, 'order_id' => (int) ($order['id'] ?? 0)]);
    }

    /**
     * "Continue to Payment" on the Pricing page (public/assets/js/pricing.js).
     * No payment provider is connected yet: this is where its checkout
     * session gets created, returning the URL to send the buyer to.
     */
    public function checkout(Request $request): void
    {
        $this->requireCsrf($request);
        $this->requirePaymentsEnabled();

        $this->json(['success' => false, 'message' => 'Online payments are being set up. Please check back soon.'], 503);
    }

    private function requirePaymentsEnabled(): void
    {
        if (!Setting::paymentsEnabled()) {
            $this->json(['success' => false, 'message' => 'Payments are not available yet. Please check back soon.'], 503);
        }
    }
}

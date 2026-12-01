<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Sanitizer;
use App\Models\PaymentOrder;
use App\Models\Setting;
use App\Models\User;
use App\Services\DodoPayments;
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
     * "Continue to Payment" on the Pricing page (public/assets/js/pricing.js):
     * creates the Dodo checkout and returns its URL for the browser to go to.
     */
    public function checkout(Request $request): void
    {
        $this->requireCsrf($request);
        $this->requirePaymentsEnabled();
        $this->rateLimit($request, 'payment_checkout', 10, 600);

        $userId = Auth::id();
        $phone = preg_replace('/\D/', '', (string) $request->input('phone', '')) ?? '';

        if (strlen($phone) !== 10) {
            $this->json(['success' => false, 'message' => 'Please enter a valid 10-digit phone number.'], 422);
        }

        $user = User::find((int) $userId);

        if ($user === null) {
            $this->json(['success' => false, 'message' => 'Could not find your account.'], 404);
        }

        if ($user['phone'] !== $phone) {
            User::update((int) $userId, ['phone' => $phone]);
        }

        try {
            $startedOrderId = Sanitizer::int($request->input('order_id', 0));
            $checkoutUrl = $this->paymentService->createCheckout(
                $user,
                Sanitizer::int($request->param('packageId')),
                $phone,
                $startedOrderId > 0 ? $startedOrderId : null
            );
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Could not start the payment. Please try again.';
            $this->json(['success' => false, 'message' => $message], 422);
        }

        $this->json(['success' => true, 'checkout_url' => $checkoutUrl]);
    }

    /**
     * Where Dodo sends the buyer back after checkout, with ?payment_id=…
     * &status=…. The status in the link is only a hint: the payment is read
     * from Dodo's API, and settled here if the webhook hasn't done it yet
     * (both go through the same exactly-once path).
     */
    public function returnCallback(Request $request): void
    {
        $paymentId = Sanitizer::string($request->input('payment_id', ''), 64);
        $outcome = 'not_found';
        $credits = 0;

        if (str_starts_with($paymentId, 'pay_')) {
            $payment = (new DodoPayments())->getPayment($paymentId);
            $order = $payment !== null ? $this->paymentService->settlePayment($payment) : null;

            if ($order !== null && (int) $order['user_id'] === Auth::id()) {
                $credits = (int) $order['credits'];
                $outcome = match ($order['status']) {
                    PaymentOrder::STATUS_PAID => 'success',
                    PaymentOrder::STATUS_FAILED => 'failed',
                    default => 'pending',
                };
            }
        }

        $this->view('payments/result', [
            'pageTitle' => 'Payment',
            'outcome' => $outcome,
            'credits' => $credits,
        ]);
    }

    /**
     * Dodo's server-to-server notice of a payment, signed per Standard
     * Webhooks. Only the payment id is taken from it: the payment itself is
     * read back from Dodo's API before anything is changed. A 5xx makes Dodo
     * retry (e.g. if its API didn't answer); anything settled answers 2xx.
     */
    public function webhook(Request $request): void
    {
        if (!DodoPayments::webhookIsValid(
            $request->header('webhook-id'),
            $request->header('webhook-timestamp'),
            $request->header('webhook-signature'),
            $request->rawBody()
        )) {
            Response::notFound();
        }

        $event = $request->all();
        $type = (string) ($event['type'] ?? '');
        $paymentId = (string) ($event['data']['payment_id'] ?? '');

        if (!str_starts_with($type, 'payment.') || $paymentId === '') {
            $this->json(['success' => true, 'ignored' => $type]);
        }

        $payment = (new DodoPayments())->getPayment($paymentId);

        if ($payment === null) {
            $this->json(['success' => false, 'message' => 'Could not read the payment from Dodo; retry later.'], 503);
        }

        $this->paymentService->settlePayment($payment);

        $this->json(['success' => true]);
    }

    private function requirePaymentsEnabled(): void
    {
        if (!Setting::paymentsOpenTo(Auth::isAdmin())) {
            $this->json(['success' => false, 'message' => 'Payments are not available yet. Please check back soon.'], 503);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Sanitizer;
use App\Core\Session;
use App\Models\Credit;
use App\Models\Package;
use App\Models\OfferStat;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Services\PaymentService;

final class AdminController extends Controller
{
    public function users(Request $request): void
    {
        $this->requireAdmin();

        $this->view('admin/users', [
            'pageTitle' => 'Admin — Users',
            'users' => $users = User::allWithBalance(),
            // Accounts per signup address, to spot one person with many accounts.
            'sharedAddresses' => array_count_values(array_filter(array_map(
                static fn (array $user): string => (string) ($user['signup_ip'] ?? ''),
                $users
            ))),
            'flash' => flash_message('admin_status'),
        ]);
    }

    /**
     * Every purchase attempt, from a "Buy Now" click to paid or failed, so
     * people whose payment didn't go through can be followed up.
     */
    public function orders(Request $request): void
    {
        $this->requireAdmin();

        $orders = PaymentOrder::allWithDetails();
        $counts = array_count_values(array_map(static fn (array $o): string => (string) $o['status'], $orders));
        $revenue = 0.0;

        foreach ($orders as $order) {
            if ($order['status'] === PaymentOrder::STATUS_PAID) {
                $revenue += (float) $order['amount_inr'];
            }
        }

        $this->view('admin/orders', [
            'pageTitle' => 'Admin — Orders',
            'orders' => $orders,
            'counts' => $counts,
            'revenue' => $revenue,
            'offerStats' => OfferStat::totals(30),
            'flash' => flash_message('admin_status'),
        ]);
    }

    /**
     * "Check with Dodo" on an order that was never confirmed — e.g. the
     * webhook didn't arrive — so a paid order still gets its credits.
     */
    public function checkOrder(Request $request): void
    {
        $this->requireAdmin();
        $this->requireCsrf($request);

        $order = PaymentOrder::find(Sanitizer::int($request->param('id')));

        if ($order === null) {
            Response::notFound('Order not found.');
        }

        $message = $order['status'] === PaymentOrder::STATUS_PAID
            ? 'This order is already paid.'
            : (new PaymentService())->recheckOrder($order);

        Session::flash('admin_status', [
            'type' => 'success',
            'message' => $order['cf_order_id'] . ': ' . $message,
        ]);

        $this->redirect(base_url('admin/orders'));
    }

    public function adjustCredits(Request $request): void
    {
        $this->requireAdmin();
        $this->requireCsrf($request);

        $userId = Sanitizer::int($request->param('id'));
        $delta = (int) $request->input('delta', 0);
        $reason = trim(Sanitizer::string($request->input('reason', ''), 190));

        $user = User::find($userId);

        if ($user === null) {
            Response::notFound('User not found.');
        }

        if ($delta === 0) {
            Session::flash('admin_status', ['type' => 'error', 'message' => 'Enter a non-zero credit amount.']);
            $this->redirect(base_url('admin/users'));
        }

        Credit::grant($userId, $delta, $reason !== '' ? $reason : Credit::REASON_ADMIN_ADJUSTMENT);

        $verb = $delta > 0 ? 'Granted' : 'Deducted';
        Session::flash('admin_status', [
            'type' => 'success',
            'message' => "{$verb} " . abs($delta) . ' credit(s) for ' . $user['email'] . '.',
        ]);

        $this->redirect(base_url('admin/users'));
    }

    public function toggleBlock(Request $request): void
    {
        $this->requireAdmin();
        $this->requireCsrf($request);

        $userId = Sanitizer::int($request->param('id'));
        $user = User::find($userId);

        if ($user === null) {
            Response::notFound('User not found.');
        }

        if ((int) $user['id'] === Auth::id()) {
            Session::flash('admin_status', ['type' => 'error', 'message' => 'You cannot block your own account.']);
            $this->redirect(base_url('admin/users'));
        }

        $block = ($user['status'] ?? 'active') !== 'blocked';
        $reason = trim(Sanitizer::string($request->input('reason', ''), 190));

        User::setBlocked($userId, $block, $reason !== '' ? $reason : null);

        Session::flash('admin_status', [
            'type' => 'success',
            'message' => ($block ? 'Blocked ' : 'Unblocked ') . $user['email'] . '.',
        ]);

        $this->redirect(base_url('admin/users'));
    }

    public function packages(Request $request): void
    {
        $this->requireAdmin();

        $this->view('admin/packages', [
            'pageTitle' => 'Admin — Packages',
            'packages' => Package::allOrdered(),
            'flash' => flash_message('admin_status'),
        ]);
    }

    public function createPackage(Request $request): void
    {
        $this->requireAdmin();
        $this->requireCsrf($request);

        $data = $this->validatePackageInput($request);

        if ($data === null) {
            $this->redirect(base_url('admin/packages'));
        }

        Package::create($data);

        Session::flash('admin_status', ['type' => 'success', 'message' => 'Package created.']);
        $this->redirect(base_url('admin/packages'));
    }

    public function updatePackage(Request $request): void
    {
        $this->requireAdmin();
        $this->requireCsrf($request);

        $id = Sanitizer::int($request->param('id'));

        if (Package::find($id) === null) {
            Response::notFound('Package not found.');
        }

        $data = $this->validatePackageInput($request);

        if ($data === null) {
            $this->redirect(base_url('admin/packages'));
        }

        Package::update($id, $data);

        Session::flash('admin_status', ['type' => 'success', 'message' => 'Package updated.']);
        $this->redirect(base_url('admin/packages'));
    }

    public function togglePackage(Request $request): void
    {
        $this->requireAdmin();
        $this->requireCsrf($request);

        $id = Sanitizer::int($request->param('id'));
        $package = Package::find($id);

        if ($package === null) {
            Response::notFound('Package not found.');
        }

        Package::setActive($id, !(bool) $package['is_active']);

        $this->redirect(base_url('admin/packages'));
    }

    /**
     * @return array<string, mixed>|null null means validation failed — a
     * flash error was already queued and the caller should redirect back.
     */
    private function validatePackageInput(Request $request): ?array
    {
        $name = trim(Sanitizer::string($request->input('name', ''), 100));
        $credits = Sanitizer::int($request->input('credits', 0));
        $price = (float) $request->input('price_inr', 0);
        $sortOrder = Sanitizer::int($request->input('sort_order', 0));
        $dodoProductId = trim(Sanitizer::string($request->input('dodo_product_id', ''), 64));

        if ($name === '' || $credits <= 0 || $price <= 0) {
            Session::flash('admin_status', [
                'type' => 'error',
                'message' => 'Please provide a name, a positive credit count, and a positive price.',
            ]);

            return null;
        }

        return [
            'name' => $name,
            'credits' => $credits,
            'price_inr' => round($price, 2),
            'sort_order' => $sortOrder,
            'dodo_product_id' => $dodoProductId !== '' ? $dodoProductId : null,
        ];
    }

    private function requireAdmin(): void
    {
        // 404, not 403 — an admin section's existence isn't information a
        // logged-in non-admin user needs confirmed.
        if (!Auth::isAdmin()) {
            Response::notFound();
        }
    }
}

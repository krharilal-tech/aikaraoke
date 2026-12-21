<?php
// Each status as the admin should read it: [label, badge classes, explanation].
$statusInfo = [
    'started' => ['Clicked Buy Now', 'bg-secondary-subtle text-secondary-emphasis', "Opened the purchase box but didn't continue to payment."],
    'created' => ['Not finished', 'bg-warning-subtle text-warning-emphasis', "Went to the payment page but hasn't paid (yet)."],
    'paid' => ['Paid', 'bg-success-subtle text-success-emphasis', 'Payment received, credits added.'],
    'failed' => ['Failed', 'bg-danger-subtle text-danger-emphasis', "The payment failed or was cancelled."],
];
?>
<section class="container py-5">
  <div class="d-flex align-items-center justify-content-between mb-4">
    <h1 class="h3 fw-bold mb-0"><i class="bi bi-receipt me-2 text-gradient"></i>Orders</h1>
    <div>
      <a href="<?= e(base_url('admin/users')) ?>" class="btn btn-sm btn-outline-secondary">Users</a>
      <a href="<?= e(base_url('admin/orders')) ?>" class="btn btn-sm btn-outline-secondary">Orders</a>
      <a href="<?= e(base_url('admin/packages')) ?>" class="btn btn-sm btn-outline-secondary">Packages</a>
    </div>
  </div>

  <?php if (!empty($flash)): ?>
    <div class="alert alert-<?= e($flash['type'] === 'success' ? 'info' : 'danger') ?> mb-4"><?= e($flash['message']) ?></div>
  <?php endif; ?>

  <div class="d-flex flex-wrap gap-2 mb-4">
    <?php foreach ($statusInfo as $status => [$label, $badge, $help]): ?>
      <span class="badge rounded-pill <?= e($badge) ?> px-3 py-2" title="<?= e($help) ?>">
        <?= e($label) ?>: <?= (int) ($counts[$status] ?? 0) ?>
      </span>
    <?php endforeach; ?>
    <span class="badge rounded-pill text-bg-dark px-3 py-2">Revenue: ₹<?= number_format($revenue, 2) ?></span>
  </div>

  <div class="glass-card p-4 mb-4">
    <h2 class="h6 fw-bold mb-1">Where people see the packs (last 30 days)</h2>
    <?php if ($offerStats === null): ?>
      <p class="text-secondary small mb-0">Not counting yet: run database/migrations/011_offer_stats.sql in phpMyAdmin.</p>
    <?php else: ?>
      <p class="text-secondary small mb-3">Each visitor counts once per place per visit. Your own admin visits aren't counted.</p>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th>Place</th><th class="text-end">Saw the packs</th><th class="text-end">Clicked Buy Now</th></tr></thead>
          <tbody>
            <?php foreach (\App\Models\OfferStat::SOURCES as $source => $label): ?>
              <tr>
                <td><?= e($label) ?></td>
                <td class="text-end"><?= (int) $offerStats[$source]['views'] ?></td>
                <td class="text-end"><?= (int) $offerStats[$source]['clicks'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <div class="glass-card p-0">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead>
          <tr>
            <th>When</th>
            <th>User</th>
            <th>Phone</th>
            <th>Package</th>
            <th>Amount</th>
            <th>Status</th>
            <th>Order ID</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($orders === []): ?>
            <tr><td colspan="7" class="text-center text-secondary py-4">No one has clicked Buy Now yet.</td></tr>
          <?php endif; ?>
          <?php foreach ($orders as $order): ?>
            <?php [$label, $badge, $help] = $statusInfo[$order['status']] ?? [$order['status'], 'text-bg-light', '']; ?>
            <tr>
              <td class="text-secondary small text-nowrap"><?= e($order['created_at']) ?></td>
              <td>
                <div><?= e($order['user_name'] ?? '—') ?></div>
                <?php if (!empty($order['user_email'])): ?>
                  <a class="small" href="mailto:<?= e($order['user_email']) ?>"><?= e($order['user_email']) ?></a>
                <?php endif; ?>
              </td>
              <td class="text-nowrap">
                <?php if (!empty($order['customer_phone'])): ?>
                  <a href="tel:<?= e($order['customer_phone']) ?>"><?= e($order['customer_phone']) ?></a>
                <?php elseif (!empty($order['user_phone'])): ?>
                  <a href="tel:<?= e($order['user_phone']) ?>" class="text-secondary"
                     title="Not saved with this order. This is the latest number on the account."><?= e($order['user_phone']) ?>*</a>
                <?php else: ?>
                  <span class="text-secondary">—</span>
                <?php endif; ?>
              </td>
              <td><?= e($order['package_name'] ?? ('#' . $order['package_id'])) ?> <span class="text-secondary small">(<?= (int) $order['credits'] ?> credits)</span></td>
              <td class="text-nowrap">₹<?= number_format((float) $order['amount_inr'], 2) ?></td>
              <td>
                <span class="badge <?= e($badge) ?>" title="<?= e($help) ?>"><?= e($label) ?></span>
                <?php if (in_array($order['status'], ['created', 'failed'], true)): ?>
                  <form method="post" action="<?= e(base_url('admin/orders/' . $order['id'] . '/check')) ?>" class="mt-1">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2 small">Check with Dodo</button>
                  </form>
                <?php endif; ?>
              </td>
              <td class="small text-secondary">
                <code><?= e($order['cf_order_id']) ?></code>
                <?php if (!empty($order['cf_payment_id'])): ?>
                  <div>Payment: <code><?= e($order['cf_payment_id']) ?></code></div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <p class="text-secondary small mt-3 mb-0">
    Phone numbers are the ones buyers gave on the payment checkout, when they gave one. * marks orders
    without one, showing the latest number on the account instead.
  </p>
</section>

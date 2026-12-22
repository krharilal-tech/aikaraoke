<section class="container py-5">
  <div class="d-flex align-items-center justify-content-between mb-4">
    <h1 class="h3 fw-bold mb-0"><i class="bi bi-people me-2 text-gradient"></i>Users</h1>
    <div>
      <a href="<?= e(base_url('admin/users')) ?>" class="btn btn-sm btn-outline-secondary">Users</a>
      <a href="<?= e(base_url('admin/orders')) ?>" class="btn btn-sm btn-outline-secondary">Orders</a>
      <a href="<?= e(base_url('admin/packages')) ?>" class="btn btn-sm btn-outline-secondary">Packages</a>
    </div>
  </div>

  <?php if ($flash): ?>
    <div class="alert alert-<?= e($flash['type'] === 'success' ? 'success' : 'danger') ?> mb-4"><?= e($flash['message']) ?></div>
  <?php endif; ?>

  <div class="glass-card p-0">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead>
          <tr>
            <th>Name</th>
            <th>Email</th>
            <th>Role</th>
            <th>Status</th>
            <th>Signed up</th>
            <th title="From the IP the account signed up from (DB-IP). Blank for accounts made before this was recorded.">Country</th>
            <th>Credits</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($users as $user): ?>
            <?php $isBlocked = ($user['status'] ?? 'active') === 'blocked'; ?>
            <tr class="<?= $isBlocked ? 'opacity-75' : '' ?>">
              <td><?= e($user['name'] ?? '—') ?></td>
              <td><?= e($user['email']) ?></td>
              <td><span class="badge text-bg-<?= $user['role'] === 'admin' ? 'dark' : 'secondary' ?>"><?= e($user['role']) ?></span></td>
              <td>
                <?php if ($isBlocked): ?>
                  <span class="badge text-bg-danger" title="<?= e($user['blocked_reason'] ?? '') ?>">blocked</span>
                <?php else: ?>
                  <span class="badge bg-success-subtle text-success-emphasis">active</span>
                <?php endif; ?>
                <?php if (!\App\Models\User::emailIsVerified($user)): ?>
                  <span class="badge bg-warning-subtle text-warning-emphasis" title="Signed up with email but hasn't clicked the confirmation link (no free credit yet)">email not confirmed</span>
                <?php endif; ?>
              </td>
              <td class="text-secondary small"><?= e($user['created_at']) ?></td>
              <?php
                $country = (string) ($user['signup_country'] ?? '');
                $countryName = $country !== '' && class_exists(\Locale::class) ? \Locale::getDisplayRegion('-' . $country, 'en') : '';
                $signupIp = (string) ($user['signup_ip'] ?? '');
              ?>
              <td class="small text-nowrap" title="<?= e(trim($countryName . ($signupIp !== '' ? ' · IP ' . $signupIp : ''), ' ·')) ?>">
                <?= $country !== '' ? e($country) : '<span class="text-secondary">—</span>' ?>
                <?php $sharing = $signupIp !== '' ? (int) ($sharedAddresses[$signupIp] ?? 1) - 1 : 0; ?>
                <?php if ($sharing > 0): ?>
                  <div><span class="badge bg-warning-subtle text-warning-emphasis"
                             title="<?= $sharing + 1 ?> accounts signed up from IP <?= e($signupIp) ?>. Many mobile users in India share an address, so check the names, emails and times before blocking.">+<?= $sharing ?> same address</span></div>
                <?php endif; ?>
              </td>
              <td class="fw-semibold"><?= (int) $user['balance'] ?></td>
              <td style="min-width:260px;">
                <form method="post" action="<?= e(base_url('admin/users/' . $user['id'] . '/credits')) ?>" class="d-flex gap-2 mb-2">
                  <?= csrf_field() ?>
                  <input type="number" name="delta" class="form-control form-control-sm" style="width:90px;" placeholder="&plusmn;5" required>
                  <input type="text" name="reason" class="form-control form-control-sm" placeholder="Reason (optional)">
                  <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
                </form>
                <?php if ($user['role'] !== 'admin'): ?>
                  <form method="post" action="<?= e(base_url('admin/users/' . $user['id'] . '/block')) ?>">
                    <?= csrf_field() ?>
                    <?php if (!$isBlocked): ?>
                      <input type="text" name="reason" class="form-control form-control-sm mb-1" placeholder="Reason (optional)">
                    <?php endif; ?>
                    <button type="submit" class="btn btn-sm <?= $isBlocked ? 'btn-outline-success' : 'btn-outline-danger' ?>">
                      <i class="bi bi-<?= $isBlocked ? 'unlock' : 'slash-circle' ?> me-1"></i><?= $isBlocked ? 'Unblock' : 'Block' ?>
                    </button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <p class="small text-secondary mt-2 mb-0"><a href="https://db-ip.com" class="text-secondary" target="_blank" rel="noopener">IP Geolocation by DB-IP</a></p>
</section>

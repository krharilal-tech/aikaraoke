<section class="container py-5">
  <div class="text-center mb-5">
    <h1 class="fw-bold mb-2">Simple, pay-as-you-go pricing</h1>
    <p class="text-secondary">1 credit = 1 karaoke video. No subscription, credits don't expire.</p>
  </div>

  <?php if (!$paymentsEnabled): ?>
    <div class="alert alert-warning text-center mx-auto mb-5" style="max-width: 640px;">
      <strong>Online payment is being set up.</strong> The karaoke maker is fully working, and every new
      account gets a free karaoke video to try it. Credit packs can be bought here as soon as payment is live.
    </div>
  <?php endif; ?>

  <?php if ($usedUpMessage !== ''): ?>
    <div class="alert alert-info text-center mx-auto mb-4" style="max-width: 640px;">
      <strong><?= e($usedUpMessage) ?></strong>
      <?php if ($paymentsEnabled): ?>
        Pick a pack to make <?= $offerSource === 'limit' ? 'this song' : 'your next one' ?>.
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div id="buyError" class="alert alert-danger text-center mx-auto mb-4 d-none" style="max-width: 640px;" role="alert"></div>

  <div class="row g-4 justify-content-center" data-offer-source="<?= e($offerSource) ?>">
    <div class="col-md-6 col-lg-3">
      <div class="glass-card p-4 h-100 text-center">
        <h6 class="text-uppercase text-secondary small fw-bold mb-2">Free</h6>
        <div class="display-6 fw-bold mb-1" id="freePrice">₹0</div>
        <p class="text-secondary small mb-4">1 karaoke on signup, with a small watermark</p>
        <a href="<?= e(base_url('register')) ?>" class="btn btn-outline-secondary w-100">Get Started</a>
      </div>
    </div>
    <?php $popularIndex = (int) floor((count($packages) - 1) / 2); ?>
    <?php foreach ($packages as $index => $package): ?>
      <?php $isPopular = $index === $popularIndex; ?>
      <div class="col-md-6 col-lg-3">
        <div class="glass-card p-4 h-100 text-center<?= $isPopular ? ' border border-2' : '' ?>" <?= $isPopular ? 'style="border-color: var(--ak-saffron, #f2650c) !important;"' : '' ?>>
          <?php if ($isPopular): ?>
            <span class="badge rounded-pill badge-tint mb-2 align-self-center">Most Popular</span>
          <?php endif; ?>
          <h6 class="text-uppercase text-secondary small fw-bold mb-2"><?= e($package['name']) ?></h6>
          <div class="display-6 fw-bold mb-1" data-pack-price="<?= (int) $package['id'] ?>">₹<?= number_format((float) $package['price_inr'], 0) ?></div>
          <p class="text-secondary small mb-4">
            <?php if ((int) $package['credits'] === 1): ?>
              1 karaoke
            <?php else: ?>
              <?= (int) $package['credits'] ?> karaokes &mdash; <span data-pack-each="<?= (int) $package['id'] ?>" data-credits="<?= (int) $package['credits'] ?>">₹<?= number_format((float) $package['price_inr'] / max((int) $package['credits'], 1), 1) ?></span> each
            <?php endif; ?>
          </p>
          <?php if ($paymentsEnabled): ?>
            <button type="button" class="buy-package-btn <?= $isPopular ? 'gradient-btn btn' : 'btn btn-outline-secondary' ?> w-100"
                    data-package-id="<?= (int) $package['id'] ?>" data-package-name="<?= e($package['name']) ?>">Buy Now</button>
          <?php else: ?>
            <button type="button" class="btn btn-outline-secondary w-100" disabled>Payment being set up</button>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <p id="localPriceNote" class="text-secondary small text-center mt-4 mb-0 d-none">
    Prices shown in your local currency. The final price depends on your billing country and is shown at checkout.
  </p>

  <div class="row justify-content-center mt-5">
    <div class="col-lg-8">
      <h5 class="fw-bold mb-3">Frequently asked questions</h5>
      <div class="mb-3">
        <div class="fw-semibold">What counts as one generation?</div>
        <p class="text-secondary small mb-0">One credit is spent per karaoke video you start rendering. If it fails due to a problem on our end, the credit is automatically refunded to your account.</p>
      </div>
      <div class="mb-3">
        <div class="fw-semibold">Do free videos have a watermark?</div>
        <p class="text-secondary small mb-0">Yes, a small "Made with KaraokAI.in" in the corner. Videos made with a pack have none.</p>
      </div>
      <div class="mb-3">
        <div class="fw-semibold">Do credits expire?</div>
        <p class="text-secondary small mb-0">No — use them whenever you like.</p>
      </div>
      <div class="mb-0">
        <div class="fw-semibold">How do I pay?</div>
        <?php if ($paymentsEnabled): ?>
          <p class="text-secondary small mb-0">Securely online, through our payment partner's checkout.</p>
        <?php else: ?>
          <p class="text-secondary small mb-0">Online payment is being set up. Until it's live, every new account gets a free karaoke video on signup.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>

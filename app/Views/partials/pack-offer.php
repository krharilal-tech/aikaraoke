<?php
/**
 * The credit packs with working Buy Now buttons, for pages other than
 * /pricing. Needs js/pricing.js on the page, which also puts the prices in
 * the visitor's currency.
 *
 * @var array<int, array<string, mixed>> $packages
 * @var string $usedUpMessage
 * @var string $source an App\Models\OfferStat source
 */
$popularIndex = (int) floor((count($packages) - 1) / 2);
?>
<div id="packOffer" class="border-top mt-4 pt-4" data-offer-source="<?= e($source) ?>">
  <h2 class="h5 fw-bold mb-1">Want to sing another song?</h2>
  <p class="text-secondary small mb-3"><?= e($usedUpMessage) ?> Pick a pack to make your next one, with no watermark. No subscription, and credits don't expire.</p>
  <div id="buyError" class="alert alert-danger d-none" role="alert"></div>
  <div class="row g-3">
    <?php foreach ($packages as $index => $package): ?>
      <div class="col-sm-4">
        <div class="border rounded-3 p-3 h-100 text-center">
          <div class="small text-secondary"><?= e($package['name']) ?></div>
          <div class="h4 fw-bold mb-0" data-pack-price="<?= (int) $package['id'] ?>">₹<?= number_format((float) $package['price_inr'], 0) ?></div>
          <div class="small text-secondary mb-3"><?= (int) $package['credits'] ?> karaoke<?= (int) $package['credits'] === 1 ? '' : 's' ?></div>
          <button type="button" class="buy-package-btn btn w-100 <?= $index === $popularIndex ? 'gradient-btn' : 'btn-outline-secondary' ?>"
                  data-package-id="<?= (int) $package['id'] ?>" data-package-name="<?= e($package['name']) ?>">Buy Now</button>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <p id="localPriceNote" class="text-secondary small mt-3 mb-0 d-none">
    Prices shown in your local currency. The final price depends on your billing country and is shown at checkout.
  </p>
</div>

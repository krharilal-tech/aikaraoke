(function ($) {
  'use strict';

  // Buy Now goes straight to the payment provider's checkout: the click is
  // recorded first (admin Orders page and email), then the checkout is
  // created for that order and the browser is sent there. The buyer's
  // details are collected on the checkout page itself.
  const $error = $('#buyError');

  function showError(message) {
    $error.text(message).removeClass('d-none');
  }

  function post(path, data) {
    return $.ajax({ url: window.AK.baseUrl + path, method: 'POST', data: data || {}, dataType: 'json' });
  }

  // Where these packs are being shown (App\Models\OfferStat): counted once
  // they're actually visible. Under a video that's only when it's finished,
  // which job-progress.js announces.
  const $offer = $('[data-offer-source]').first();
  const offerSource = $offer.data('offer-source') || 'other';
  let offerReported = false;

  function reportOffer() {
    if (offerReported || !$offer.is(':visible')) {
      return;
    }

    offerReported = true;
    post('/pricing/seen', { from: offerSource });
  }

  reportOffer();
  $(document).on('ak:job-completed', reportOffer);

  // Visitors outside India see each pack in their own currency, as Dodo's
  // checkout will show it. Anything unexpected leaves the INR prices alone.
  function money(amount, price) {
    return new Intl.NumberFormat(undefined, { style: 'currency', currency: price.currency })
      .format(amount / Math.pow(10, price.decimals));
  }

  function showLocalPrices() {
    const timeZone = Intl.DateTimeFormat().resolvedOptions().timeZone;

    if (!timeZone || timeZone === 'Asia/Kolkata' || timeZone === 'Asia/Calcutta') {
      return;
    }

    $.getJSON(window.AK.baseUrl + '/pricing/local', { tz: timeZone }).done(function (response) {
      const prices = (response && response.prices) || {};
      const $prices = $('[data-pack-price]');
      const complete = $prices.length > 0 && $prices.toArray().every(function (el) {
        return prices[$(el).data('pack-price')];
      });

      if (!complete) {
        return;
      }

      $prices.each(function () {
        const price = prices[$(this).data('pack-price')];
        $(this).text(money(price.amount, price));
      });

      $('[data-pack-each]').each(function () {
        const price = prices[$(this).data('pack-each')];
        $(this).text(money(price.amount / $(this).data('credits'), price));
      });

      // Only on the pricing page.
      $('#freePrice').text(new Intl.NumberFormat(undefined, {
        style: 'currency',
        currency: prices[$prices.first().data('pack-price')].currency,
        minimumFractionDigits: 0,
        maximumFractionDigits: 0,
      }).format(0));
      $('#localPriceNote').removeClass('d-none');
    });
  }

  showLocalPrices();

  $('.buy-package-btn').on('click', function () {
    if (!window.AK.isAuthenticated) {
      window.location.href = window.AK.baseUrl + '/login?next=' + encodeURIComponent('/pricing?from=' + offerSource);
      return;
    }

    const $btn = $(this);
    const label = $btn.html();
    const packageId = $btn.data('package-id');

    $error.addClass('d-none');
    $('.buy-package-btn').prop('disabled', true);
    $btn.html('<span class="spinner-border spinner-border-sm me-2"></span>Opening checkout…');

    function fail(xhr) {
      const message = (xhr && xhr.responseJSON && xhr.responseJSON.message) || 'Could not start the payment. Please try again.';
      showError(message);
      $('.buy-package-btn').prop('disabled', false);
      $btn.html(label);
    }

    // The click is still worth recording if that request fails; checkout
    // then just records a new order.
    post('/payments/' + packageId + '/start', { from: offerSource })
      .then(function (response) { return (response && response.order_id) || ''; }, function () { return ''; })
      .then(function (orderId) { return post('/payments/' + packageId + '/checkout', { order_id: orderId }); })
      .then(function (response) {
        if (!response || !response.success || !response.checkout_url) {
          fail({ responseJSON: response });
          return;
        }

        window.location.href = response.checkout_url;
      }, fail);
  });
})(jQuery);

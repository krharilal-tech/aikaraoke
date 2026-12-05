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

  $('.buy-package-btn').on('click', function () {
    if (!window.AK.isAuthenticated) {
      window.location.href = window.AK.baseUrl + '/login?next=%2Fpricing';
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
    post('/payments/' + packageId + '/start')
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

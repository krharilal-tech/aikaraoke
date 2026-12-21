/**
 * Google Analytics. A file rather than Google's inline snippet because the
 * Content-Security-Policy (App\Core\Application) blocks inline scripts; it
 * also has to allow Google's own domains.
 */
(function () {
  'use strict';

  window.dataLayer = window.dataLayer || [];
  window.gtag = function () {
    window.dataLayer.push(arguments);
  };

  // No analytics cookies in the EEA, UK and Switzerland, where they need the
  // visitor's consent first and the site doesn't ask for it.
  window.gtag('consent', 'default', {
    analytics_storage: 'denied',
    ad_storage: 'denied',
    ad_user_data: 'denied',
    ad_personalization: 'denied',
    region: [
      'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IS', 'IT', 'LI',
      'LV', 'LT', 'LU', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'GB', 'CH',
    ],
  });

  window.gtag('js', new Date());
  // No advertising features, as the privacy policy says.
  window.gtag('config', 'G-LJ1GP9EZBJ', {
    allow_google_signals: false,
    allow_ad_personalization_signals: false,
  });
})();

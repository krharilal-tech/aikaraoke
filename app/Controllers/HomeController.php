<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Session;
use App\Models\Credit;
use App\Models\OfferStat;
use App\Models\Package;
use App\Models\Setting;
use App\Services\LocalPricing;

final class HomeController extends Controller
{
    public function index(Request $request): void
    {
        $this->view('home/index', [
            'pageTitle' => 'Home',
            'metaTitle' => 'KaraokAI – AI Karaoke Maker: Turn Your Songs into Karaoke Videos',
            'metaDescription' => 'Turn your songs into karaoke videos. Upload an audio or video file and KaraokAI removes the vocals, syncs the lyrics word by word and renders a ready-to-sing 1080p MP4. Works with Tamil, Malayalam, Hindi, English and many more languages.',
            'canonicalPath' => '/',
            'pageScript' => 'js/home.js',
            'maxDurationSeconds' => (int) Setting::get('max_video_length_seconds', '600'),
        ]);
    }

    public function pricing(Request $request): void
    {
        $source = OfferStat::source($request->input('from'));
        $usedUpMessage = Auth::check() ? Credit::usedUpMessage((int) Auth::id()) : '';

        $this->view('pricing/index', [
            'offerSource' => $source,
            'usedUpMessage' => $usedUpMessage,
            'pageTitle' => 'Pricing',
            'pageScript' => 'js/pricing.js',
            'packages' => Package::activeOrdered(),
            'paymentsEnabled' => Setting::paymentsOpenTo(Auth::isAdmin()),
        ]);
    }

    /**
     * pricing.js reports that the credit packs were on screen. Counted by the
     * browser rather than on page load, which leaves most bots out, and once
     * per visit for each place they were seen.
     */
    public function offerSeen(Request $request): void
    {
        $this->requireCsrf($request);
        $this->rateLimit($request, 'offer_seen', 60, 600);

        $source = OfferStat::source($request->input('from'));

        if (!Auth::isAdmin() && !Session::has('offer_seen_' . $source)) {
            Session::set('offer_seen_' . $source, true);
            OfferStat::recordView($source);
        }

        $this->json(['success' => true]);
    }

    /**
     * Pack prices in the visitor's currency, for pricing.js to show in place
     * of INR. No prices means "keep showing INR".
     */
    public function localPrices(Request $request): void
    {
        $country = LocalPricing::countryForTimeZone((string) $request->input('tz', ''));
        $prices = $country !== null && Setting::paymentsOpenTo(Auth::isAdmin())
            ? LocalPricing::forCountry($country, Package::activeOrdered())
            : [];

        $this->json(['success' => true, 'prices' => (object) $prices]);
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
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
        $this->view('pricing/index', [
            'pageTitle' => 'Pricing',
            'pageScript' => 'js/pricing.js',
            'packages' => Package::activeOrdered(),
            'paymentsEnabled' => Setting::paymentsOpenTo(Auth::isAdmin()),
        ]);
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

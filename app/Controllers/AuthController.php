<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Csrf;
use App\Core\Logger;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Sanitizer;
use App\Core\Session;
use App\Models\User;
use App\Services\AdminNotifier;
use App\Services\GoogleOAuthService;
use App\Services\EmailVerification;
use App\Services\FreeCredit;
use App\Services\SignupGuard;
use Throwable;

final class AuthController extends Controller
{
    public function showLogin(Request $request): void
    {
        if (Auth::check()) {
            $this->redirect(base_url('/'));
        }

        $this->view('auth/login', [
            'pageTitle' => 'Sign In',
            'next' => (string) $request->input('next', ''),
            'error' => $request->input('suspended') !== null
                ? 'This account has been suspended. Contact support if you believe this is a mistake.'
                : null,
            'googleEnabled' => (new GoogleOAuthService())->isConfigured(),
        ], layout: 'layouts/blank');
    }

    public function showRegister(Request $request): void
    {
        if (Auth::check()) {
            $this->redirect(base_url('/'));
        }

        $this->view('auth/register', [
            'pageTitle' => 'Create Account',
            'next' => (string) $request->input('next', ''),
            'error' => null,
            'formLoadedAt' => time(),
            'googleEnabled' => (new GoogleOAuthService())->isConfigured(),
        ], layout: 'layouts/blank');
    }

    public function register(Request $request): void
    {
        $token = $request->input('_csrf');

        if (!Csrf::verify(is_string($token) ? $token : null)) {
            $this->renderRegisterError('Your session expired. Please try again.');
        }

        if (RateLimiter::tooManyAttempts('register:' . $request->ip(), 5, 300)) {
            $this->renderRegisterError('Too many attempts. Please wait a few minutes and try again.');
        }

        $name = trim((string) $request->input('name', ''));
        $email = Sanitizer::email($request->input('email', ''));
        $password = (string) $request->input('password', '');

        if ($name === '') {
            $this->renderRegisterError('Please enter your name.');
        }

        if ($email === null) {
            $this->renderRegisterError('Please enter a valid email address.');
        }

        if (strlen($password) < 8) {
            $this->renderRegisterError('Password must be at least 8 characters.');
        }

        $spamReason = SignupGuard::rejectionReason($request->all(), $email, $request->ip());

        if ($spamReason !== null) {
            $this->renderRegisterError($spamReason);
        }

        if (User::findByEmail($email) !== null) {
            $this->renderRegisterError('An account with that email already exists. Try signing in instead.');
        }

        // The free credit waits until the emailed link is clicked
        // (verifyEmail()), so an address the person can't read gets nothing.
        $userId = (int) User::createUser($email, $password, 'user', $name, false);
        User::recordSignupLocation($userId, $this->signupIp($request));
        $user = User::find($userId) ?? ['id' => $userId, 'email' => $email, 'name' => $name];

        $sent = EmailVerification::send($user);

        AdminNotifier::userRegistered($userId, $email, $name, 'password (email not yet confirmed)');

        Auth::login($userId);

        Session::flash('account_status', [
            'type' => $sent ? 'success' : 'warning',
            'message' => $sent
                ? 'Almost done! We sent a link to ' . $email . '. Click it to confirm your email and get your free karaoke video.'
                : 'Your account is created, but we couldn\'t send the confirmation email. Use "Resend" in the banner above, or contact support.',
        ]);

        $this->redirect($this->resolveNext((string) $request->input('next', '')));
    }

    /**
     * Kicks off the OAuth flow: stash a random state value in the session
     * (compared back in the callback to block CSRF) and send the browser to
     * Google's consent screen.
     */
    public function redirectToGoogle(Request $request): void
    {
        $google = new GoogleOAuthService();

        if (!$google->isConfigured()) {
            $this->renderLoginError('Google sign-in is not configured on this server.');
        }

        $state = bin2hex(random_bytes(16));
        Session::set('_google_oauth_state', $state);
        Session::set('_google_oauth_next', (string) $request->input('next', ''));

        $this->redirect($google->authorizeUrl($state));
    }

    public function handleGoogleCallback(Request $request): void
    {
        $google = new GoogleOAuthService();

        $expectedState = Session::get('_google_oauth_state');
        Session::remove('_google_oauth_state');

        $state = (string) $request->input('state', '');

        if ($expectedState === null || !hash_equals((string) $expectedState, $state)) {
            $this->renderLoginError('Google sign-in failed (invalid state). Please try again.');
        }

        $code = (string) $request->input('code', '');

        if ($code === '') {
            $this->renderLoginError('Google sign-in was cancelled.');
        }

        try {
            $profile = $google->handleCallback($code);
        } catch (Throwable $e) {
            Logger::error('Google OAuth callback failed', ['error' => $e->getMessage()]);
            $this->renderLoginError('Google sign-in failed. Please try again.');

            return;
        }

        $user = User::findByGoogleId($profile['google_id']);
        $isNewUser = false;

        if ($user === null) {
            // Same email already registered the traditional way — link this
            // Google identity to that existing account instead of creating
            // a duplicate, so "sign in with Google" and "sign in with
            // password" both land on the same account for that email.
            $existingByEmail = User::findByEmail($profile['email']);

            if ($existingByEmail !== null) {
                User::linkGoogleId((int) $existingByEmail['id'], $profile['google_id']);

                // Google has confirmed this address, so an unconfirmed
                // email sign-up is confirmed now, with its free credit.
                if (User::markEmailVerified((int) $existingByEmail['id'])
                    && !FreeCredit::grant((int) $existingByEmail['id'], $this->signupIp($request))) {
                    Session::flash('account_status', ['type' => 'warning', 'message' => FreeCredit::WITHHELD_MESSAGE]);
                }

                $user = User::find((int) $existingByEmail['id']);
            } else {
                $userId = (int) User::createGoogleUser($profile['email'], $profile['google_id'], $profile['name']);
                User::recordSignupLocation($userId, $this->signupIp($request));
                $user = User::find($userId);
                $isNewUser = true;
            }
        }

        if ($user === null) {
            $this->renderLoginError('Google sign-in failed. Please try again.');

            return;
        }

        if (($user['status'] ?? 'active') === 'blocked') {
            $this->renderLoginError('This account has been suspended. Contact support if you believe this is a mistake.');

            return;
        }

        Auth::login((int) $user['id']);

        if ($isNewUser) {
            $granted = FreeCredit::grant((int) $user['id'], $this->signupIp($request));
            AdminNotifier::userRegistered(
                (int) $user['id'],
                (string) $user['email'],
                $user['name'] ?? null,
                'google' . ($granted ? '' : ' (free credit withheld: same network or browser as recent free accounts)')
            );

            if (!$granted) {
                Session::flash('account_status', ['type' => 'warning', 'message' => FreeCredit::WITHHELD_MESSAGE]);
            }
        }

        FreeCredit::markBrowserIfUsed((int) $user['id']);

        $next = (string) Session::get('_google_oauth_next', '');
        Session::remove('_google_oauth_next');

        $this->redirect($this->resolveNext($next));
    }

    /**
     * The visitor's IP, recorded on new accounts. A local install only ever
     * sees 127.0.0.1, which has no country, so there GEOIP_TEST_IP in .env
     * stands in for it; that setting is ignored unless APP_ENV is "local".
     */
    private function signupIp(Request $request): string
    {
        $testIp = (string) env('GEOIP_TEST_IP', '');

        if (config('app.env') === 'local' && filter_var($testIp, FILTER_VALIDATE_IP) !== false) {
            return $testIp;
        }

        return $request->ip();
    }

    /**
     * The "Confirm my email" link. Works whether or not the person is signed
     * in on this browser; the free credit is granted the first time only.
     */
    public function verifyEmail(Request $request): void
    {
        $user = User::find(Sanitizer::int($request->input('u', 0)));
        $expires = Sanitizer::int($request->input('x', 0));
        $signature = (string) $request->input('s', '');

        if ($user !== null && User::emailIsVerified($user)) {
            $flash = ['type' => 'success', 'message' => 'Your email is already confirmed.'];
        } elseif ($user === null || !EmailVerification::linkIsValid($user, $expires, $signature)) {
            $flash = [
                'type' => 'danger',
                'message' => EmailVerification::linkHasExpired($expires)
                    ? 'That confirmation link has expired. Sign in and use "Resend" to get a new one.'
                    : 'That confirmation link isn\'t valid. Sign in and use "Resend" to get a new one.',
            ];
        } else {
            $granted = User::markEmailVerified((int) $user['id']) && FreeCredit::grant((int) $user['id'], $request->ip());

            $flash = $granted
                ? ['type' => 'success', 'message' => 'Email confirmed! Your free karaoke video credit has been added.']
                : ['type' => 'warning', 'message' => 'Email confirmed! ' . FreeCredit::WITHHELD_MESSAGE];
        }

        Session::flash('account_status', $flash);
        $this->redirect(base_url(Auth::check() ? '/' : 'login'));
    }

    /**
     * "Resend" in the unconfirmed-email banner.
     */
    public function resendVerification(Request $request): void
    {
        $this->requireCsrf($request);

        $user = User::find((int) Auth::id());

        if ($user === null || User::emailIsVerified($user)) {
            $this->redirect(base_url('/'));
        }

        if (RateLimiter::tooManyAttempts('verify-resend:' . $user['id'], 3, 900)) {
            Session::flash('account_status', [
                'type' => 'warning',
                'message' => 'We\'ve sent a few already. Please check your inbox and spam folder, or try again in 15 minutes.',
            ]);
            $this->redirect(base_url('/'));
        }

        $sent = EmailVerification::send($user);

        Session::flash('account_status', [
            'type' => $sent ? 'success' : 'danger',
            'message' => $sent
                ? 'Sent! Check ' . $user['email'] . ' (and the spam folder) for the confirmation link.'
                : 'We couldn\'t send the email just now. Please try again later or contact support.',
        ]);

        $this->redirect(base_url('/'));
    }

    public function login(Request $request): void
    {
        $token = $request->input('_csrf');

        if (!Csrf::verify(is_string($token) ? $token : null)) {
            $this->renderLoginError('Your session expired. Please try again.');
        }

        $key = 'login:' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 5, 300)) {
            $this->renderLoginError('Too many attempts. Please wait a few minutes and try again.');
        }

        $email = Sanitizer::email($request->input('email', ''));
        $password = (string) $request->input('password', '');

        $user = $email !== null ? User::findByEmail($email) : null;

        if ($user === null || !User::verifyPassword($user, $password)) {
            $this->renderLoginError('Invalid email or password.');
        }

        if (($user['status'] ?? 'active') === 'blocked') {
            $this->renderLoginError('This account has been suspended. Contact support if you believe this is a mistake.');
        }

        Auth::login((int) $user['id']);
        FreeCredit::markBrowserIfUsed((int) $user['id']);

        $this->redirect($this->resolveNext((string) $request->input('next', '')));
    }

    public function logout(Request $request): void
    {
        Auth::logout();
        $this->redirect(base_url('login'));
    }

    /**
     * A "next" value only ever comes from our own redirect (the router's
     * denyUnauthenticated(), or a form's hidden field we rendered
     * ourselves) — but it's still attacker-reachable via a crafted login
     * URL, so only a same-site relative path is honored; anything else
     * (an absolute URL, protocol-relative "//evil.com") falls back to home
     * rather than turning login into an open redirect.
     */
    private function resolveNext(string $next): string
    {
        return ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//'))
            ? base_url(ltrim($next, '/'))
            : base_url('/');
    }

    private function renderLoginError(string $message): never
    {
        $this->view('auth/login', [
            'pageTitle' => 'Sign In',
            'next' => '',
            'error' => $message,
            'googleEnabled' => (new GoogleOAuthService())->isConfigured(),
        ], layout: 'layouts/blank');

        exit;
    }

    private function renderRegisterError(string $message): never
    {
        $this->view('auth/register', [
            'pageTitle' => 'Create Account',
            'next' => '',
            'error' => $message,
            'formLoadedAt' => time(),
            'googleEnabled' => (new GoogleOAuthService())->isConfigured(),
        ], layout: 'layouts/blank');

        exit;
    }
}

<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserApprovalStatus;
use App\Helpers\ConfigHelper;
use App\Http\Controllers\Controller;
use App\Services\SocialAuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;

class GoogleAuthController extends Controller
{
    /**
     * Redirect user to Google for OAuth authorization.
     */
    public function redirect(Request $request)
    {
        if (! config('services.google.enabled')) {
            return redirect()->route('login')->withErrors([
                'google' => 'Login dengan Google tidak diaktifkan pada aplikasi ini.',
            ]);
        }

        // Logout any existing session so re-authentication works
        // when the Google account changes (e.g. account switching)
        if (Auth::check()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        // Carry the caller's intent through the OAuth round-trip so a
        // "Login with Google" click can never silently create an account.
        // Unknown/missing values default to login — the safer behaviour.
        $request->session()->put('google_auth_context',
            $request->query('context') === 'register' ? 'register' : 'login'
        );

        return Socialite::driver('google')->redirect();
    }

    /**
     * Handle callback from Google after authorization.
     */
    public function callback(Request $request, SocialAuthService $socialAuth)
    {
        if (! config('services.google.enabled')) {
            return redirect()->route('login')->withErrors([
                'google' => 'Login dengan Google tidak diaktifkan pada aplikasi ini.',
            ]);
        }

        if ($request->has('error')) {
            Log::warning('Google callback error', [
                'error' => $request->input('error'),
                'description' => $request->input('error_description'),
            ]);

            return redirect()->route('login')->withErrors([
                'google' => $request->input('error_description', 'Autentikasi Google dibatalkan.'),
            ]);
        }

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (InvalidStateException $e) {
            // Session state mismatch — usually the login page and the callback
            // were opened on different origins (e.g. tunnel URL vs localhost),
            // or the session expired before Google redirected back.
            Log::warning('Google authentication invalid state', [
                'url' => $request->fullUrl(),
                'session_id' => $request->hasSession() ? $request->session()->getId() : null,
            ]);

            return redirect()->route('login')->withErrors([
                'google' => 'Sesi login tidak valid. Pastikan Anda membuka aplikasi dari alamat yang sama dengan redirect URI, lalu coba lagi.',
            ]);
        } catch (\Exception $e) {
            Log::error('Google authentication error', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return redirect()->route('login')->withErrors([
                'google' => 'Gagal autentikasi dengan Google. Silakan coba lagi.',
            ]);
        }

        $registerIntent = $request->session()->pull('google_auth_context', 'login') === 'register';

        $user = $socialAuth->resolveGoogleUser($googleUser, $registerIntent);

        // No account resolved: a login attempt for an unregistered Google
        // account, or a registration attempt while registration is closed.
        if (! $user) {
            return redirect()->route('login')->withErrors([
                'google' => $registerIntent
                    ? ConfigHelper::getRegistrationClosedMessage()
                    : 'Akun Google ini belum terdaftar. Silakan daftar terlebih dahulu melalui halaman registrasi.',
            ]);
        }

        // Account exists but is still waiting for admin approval
        if ($user->approval_status === UserApprovalStatus::Pending) {
            return redirect()->route('login')->with('status', $registerIntent
                ? 'Pendaftaran berhasil! Akun Anda menunggu approval dari administrator.'
                : 'Akun Anda masih menunggu approval dari administrator.'
            );
        }

        if (! $user->is_active) {
            return redirect()->route('login')->withErrors([
                'google' => 'Akun Anda tidak aktif. Hubungi administrator.',
            ]);
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        Log::info('Google login successful', ['user_id' => $user->id, 'email' => $user->email]);

        $request->session()->flash('sso_success', "Selamat datang, {$user->name}! Anda berhasil login melalui Google.");

        return redirect()->intended(route('dashboard'));
    }
}

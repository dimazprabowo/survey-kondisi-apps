<x-auth-shell>
    <div class="mb-8">
        <h2 class="text-2xl sm:text-3xl font-bold text-gray-900 dark:text-white">Selamat Datang</h2>
        <p class="text-gray-600 dark:text-gray-400 mt-2 text-sm sm:text-base">Silakan login untuk melanjutkan</p>
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form wire:submit="login" class="space-y-6">
        <!-- Email Address -->
        <div>
            <x-input-label for="email" value="Email" :required="true" />
            <x-text-input wire:model="form.email" id="email" class="block mt-1 w-full" type="email" name="email" required autofocus autocomplete="username" placeholder="nama@email.com" />
            <x-input-error :messages="$errors->get('form.email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div>
            <x-input-label for="password" value="Password" :required="true" />
            <div class="relative">
                <x-text-input
                    wire:model="form.password"
                    id="password"
                    class="block mt-1 w-full pr-10"
                    type="{{ $showPassword ? 'text' : 'password' }}"
                    name="password"
                    required
                    autocomplete="current-password"
                    placeholder="••••••••"
                />
                <button
                    type="button"
                    wire:click="togglePasswordVisibility"
                    class="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600 dark:hover:text-gray-300 transition-colors"
                >
                    @if($showPassword)
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/>
                        </svg>
                    @else
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                        </svg>
                    @endif
                </button>
            </div>
            <x-input-error :messages="$errors->get('form.password')" class="mt-2" />
        </div>

        <!-- Remember Me -->
        <div class="flex items-center justify-between">
            <label for="remember" class="inline-flex items-center">
                <input wire:model="form.remember" id="remember" type="checkbox" class="rounded dark:bg-gray-900 border-gray-300 dark:border-gray-700 text-blue-600 shadow-sm focus:ring-blue-500 dark:focus:ring-blue-600 dark:focus:ring-offset-gray-800" name="remember">
                <span class="ms-2 text-sm text-gray-600 dark:text-gray-400">Ingat saya</span>
            </label>

            @if (Route::has('password.request'))
                <a class="text-sm text-blue-600 dark:text-blue-400 hover:text-blue-800 dark:hover:text-blue-300" href="{{ route('password.request') }}" wire:navigate>
                    Lupa password?
                </a>
            @endif
        </div>

        @if($this->isRecaptchaEnabled())
        <!-- reCAPTCHA v2 Checkbox -->
        <div class="space-y-3">
            <!-- Hidden input to store token -->
            <input type="hidden" id="recaptcha-token-input" wire:model="form.recaptcha_token">

            <div id="recaptcha-wrapper" class="flex justify-center">
                <div id="recaptcha-container" wire:ignore></div>
            </div>

            <!-- Reload Button -->
            <div class="flex items-center justify-center gap-4 mt-3">
                <button type="button" onclick="window.reloadRecaptcha()" class="inline-flex items-center gap-2 text-sm text-blue-600 dark:text-blue-400 hover:text-blue-800 dark:hover:text-blue-300 font-medium transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                    </svg>
                    <span>Reload reCAPTCHA</span>
                </button>
            </div>

            @error('form.recaptcha_token')
                <p class="text-sm text-red-600 dark:text-red-400 text-center">{{ $message }}</p>
            @enderror
        </div>
        @endif

        <button type="submit"
            class="w-full inline-flex items-center justify-center px-4 py-3 bg-blue-600 border border-transparent rounded-lg font-semibold text-base text-white uppercase tracking-widest hover:bg-blue-700 focus:bg-blue-700 active:bg-blue-900 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150 disabled:opacity-50 disabled:cursor-not-allowed"
            wire:loading.attr="disabled"
            wire:target="login">

            <span class="inline-flex items-center justify-center gap-2">

                <!-- ICON LOADING -->
                <svg wire:loading wire:target="login"
                    class="animate-spin h-5 w-5 text-white"
                    xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>

                <!-- TEKS NORMAL -->
                <span wire:loading.class="hidden" wire:target="login">
                    Masuk
                </span>

                <!-- TEKS LOADING -->
                <span wire:loading wire:target="login">
                    Memproses...
                </span>

            </span>
        </button>

        @if($this->isRecaptchaEnabled())
        <!-- reCAPTCHA Badge Info -->
        <div class="text-xs text-gray-500 dark:text-gray-400 text-center mt-4">
            This site is protected by reCAPTCHA and the Google
            <a href="https://policies.google.com/privacy" target="_blank" class="text-blue-600 dark:text-blue-400 hover:underline">Privacy Policy</a> and
            <a href="https://policies.google.com/terms" target="_blank" class="text-blue-600 dark:text-blue-400 hover:underline">Terms of Service</a> apply.
        </div>
        @endif
    </form>

    {{-- Ambil & hapus flash error passkey sebelum komponen render —
         supaya ditampilkan ulang di blok error bersama di bawah (gaya konsisten dengan error SSO/Google). --}}
    @php
        $passkeyError = session()->pull('authenticatePasskey::message');
    @endphp

    @if(config('services.sso.enabled') || config('services.google.enabled') || config('passkeys.enabled'))
        <!-- External Login Divider -->
        <div class="relative my-6">
            <div class="absolute inset-0 flex items-center">
                <div class="w-full border-t border-gray-300 dark:border-gray-600"></div>
            </div>
            <div class="relative flex justify-center text-sm">
                <span class="px-3 bg-white dark:bg-gray-800 text-gray-500 dark:text-gray-400">atau</span>
            </div>
        </div>

        @if(config('services.sso.enabled'))
        <!-- SSO Login Button -->
        <a href="{{ route('sso.redirect') }}"
           x-data="{ loading: false }"
           @click="loading = true"
           :class="loading ? 'opacity-70 pointer-events-none' : ''"
           class="w-full inline-flex items-center justify-center gap-3 px-4 py-3 bg-white dark:bg-gray-700 border-2 border-blue-200 dark:border-blue-700 rounded-lg font-semibold text-sm text-blue-700 dark:text-blue-300 hover:bg-blue-50 dark:hover:bg-blue-900/30 hover:border-blue-400 dark:hover:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150">
            <svg x-show="!loading" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/>
            </svg>
            <svg x-show="loading" x-cloak class="animate-spin w-5 h-5" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
            </svg>
            <span x-text="loading ? 'Menghubungkan ke SSO...' : 'Login dengan SSO Server'"></span>
        </a>
        @endif

        @if(config('services.google.enabled'))
        <!-- Google Login Button -->
        <a href="{{ route('google.redirect') }}"
           x-data="{ loading: false }"
           @click="loading = true"
           :class="loading ? 'opacity-70 pointer-events-none' : ''"
           class="mt-3 w-full inline-flex items-center justify-center gap-3 px-4 py-3 bg-white dark:bg-gray-700 border-2 border-gray-200 dark:border-gray-600 rounded-lg font-semibold text-sm text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-600/50 hover:border-gray-300 dark:hover:border-gray-500 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150">
            <svg x-show="!loading" class="w-5 h-5" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                <path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4"/>
                <path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/>
                <path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z" fill="#FBBC05"/>
                <path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z" fill="#EA4335"/>
            </svg>
            <svg x-show="loading" x-cloak class="animate-spin w-5 h-5" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
            </svg>
            <span x-text="loading ? 'Menghubungkan ke Google...' : 'Masuk dengan Google'"></span>
        </a>
        @endif

        @if(config('passkeys.enabled'))
        <!-- Passkey Login Button — flow dimiliki sendiri agar state loading akurat
             (cancel/error di prompt browser langsung melepas spinner) -->
        <form id="passkey-login-form" method="POST" action="{{ route('passkeys.login') }}" class="hidden">
            @csrf
        </form>
        <div x-data="{
                loading: false,
                async login() {
                    if (this.loading) return;
                    this.loading = true;
                    try {
                        const response = await fetch(@js(route('passkeys.authentication_options')));
                        const options = await response.json();
                        const result = await window.startAuthentication({ optionsJSON: options });
                        const form = document.getElementById('passkey-login-form');
                        form.addEventListener('formdata', ({ formData }) => {
                            formData.set('remember', false);
                            formData.set('start_authentication_response', JSON.stringify(result));
                        });
                        form.submit();
                    } catch (e) {
                        // User membatalkan prompt, timeout, atau passkey tidak tersedia
                        this.loading = false;
                    }
                },
             }"
             @click="login()"
             :class="loading ? 'opacity-70 pointer-events-none' : ''"
             class="mt-3 w-full inline-flex items-center justify-center gap-3 px-4 py-3 bg-gray-900 dark:bg-gray-600 border-2 border-gray-900 dark:border-gray-500 rounded-lg font-semibold text-sm text-white hover:bg-gray-800 dark:hover:bg-gray-500 focus:outline-none focus:ring-2 focus:ring-gray-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150 cursor-pointer">
            <svg x-show="!loading" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 5.25a3 3 0 013 3m3 0a6 6 0 01-7.029 5.912c-.563-.097-1.159.026-1.563.43L10.5 17.25H8.25v2.25H6v2.25H2.25v-2.818c0-.597.237-1.17.659-1.591l6.499-6.499c.404-.404.527-1 .43-1.563A6 6 0 1121.75 8.25z"/>
            </svg>
            <svg x-show="loading" x-cloak class="animate-spin w-5 h-5" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
            </svg>
            <span x-text="loading ? 'Menunggu passkey...' : 'Masuk dengan Passkey'"></span>
        </div>
        @endif

        @if($errors->has('sso') || $errors->has('google') || $passkeyError)
            <div class="mt-3 p-3 bg-red-50 dark:bg-red-900/20 rounded-lg border border-red-200 dark:border-red-800">
                <p class="text-sm text-red-600 dark:text-red-400">{{ $errors->first('sso') ?: ($errors->first('google') ?: $passkeyError) }}</p>
            </div>
        @endif
    @endif

    @php
        $registrationOpen = \App\Helpers\ConfigHelper::isRegistrationOpen();
        $deadline = \App\Helpers\ConfigHelper::getRegistrationDeadline();
        $showCountdown = \App\Helpers\ConfigHelper::shouldShowRegistrationCountdown();
        $daysRemaining = \App\Helpers\ConfigHelper::getRegistrationDaysRemaining();
    @endphp

    <!-- Registration Section -->
    @if($registrationOpen)
        <div class="mt-6 pt-6 border-t border-gray-200 dark:border-gray-700">
            <div class="text-center mb-4">
                <p class="text-sm text-gray-600 dark:text-gray-400">Belum punya akun?</p>

                @if($showCountdown && $daysRemaining !== null)
                    <div class="mt-2 inline-flex items-center gap-2 px-3 py-1.5 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-full">
                        <svg class="w-4 h-4 text-amber-600 dark:text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                        <span class="text-xs font-medium text-amber-700 dark:text-amber-300">
                            @if($daysRemaining == 0)
                                Pendaftaran ditutup hari ini!
                            @elseif($daysRemaining == 1)
                                Sisa 1 hari lagi
                            @else
                                Sisa {{ $daysRemaining }} hari lagi
                            @endif
                        </span>
                    </div>
                @endif
            </div>

            <a href="{{ route('register') }}"
               wire:navigate
               x-data="{ loading: false }"
               @click="loading = true"
               :class="loading ? 'opacity-70 pointer-events-none' : ''"
               class="w-full inline-flex items-center justify-center gap-2 px-4 py-3 bg-green-700 hover:bg-green-800 border border-transparent rounded-lg font-semibold text-sm text-white shadow-lg shadow-green-700/25 hover:shadow-green-700/40 focus:outline-none focus:ring-2 focus:ring-green-600 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition-all duration-200 transform hover:scale-[1.02]">
                <svg x-show="!loading" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/>
                </svg>
                <svg x-show="loading" x-cloak class="animate-spin w-5 h-5" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                </svg>
                <span x-text="loading ? 'Memuat...' : 'Daftar Sekarang'"></span>
            </a>

            @if($deadline)
                <p class="text-xs text-gray-500 dark:text-gray-400 text-center mt-3">
                    Pendaftaran dibuka hingga {{ \App\Helpers\ConfigHelper::getFormattedRegistrationDeadline('d F Y') }}
                </p>
            @endif
        </div>
    @else
        <div class="mt-6 pt-6 border-t border-gray-200 dark:border-gray-700">
            <div class="p-4 bg-gray-100 dark:bg-gray-700/50 rounded-lg border border-gray-200 dark:border-gray-600">
                <div class="flex items-start gap-3">
                    <div class="flex-shrink-0">
                        <svg class="w-5 h-5 text-gray-500 dark:text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
                        </svg>
                    </div>
                    <div>
                        <p class="text-sm font-medium text-gray-700 dark:text-gray-300">Pendaftaran Ditutup</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">
                            {{ \App\Helpers\ConfigHelper::getRegistrationClosedMessage() }}
                        </p>
                    </div>
                </div>
            </div>
        </div>
    @endif
</x-auth-shell>

@if($this->isRecaptchaEnabled())
@script
<script>
// Use window object to avoid redeclaration
window.recaptchaWidgetId = window.recaptchaWidgetId || null;
window.recaptchaRendered = window.recaptchaRendered || false;

// Render reCAPTCHA v2
window.renderRecaptcha = function() {
    if (typeof grecaptcha === 'undefined') {
        setTimeout(window.renderRecaptcha, 100);
        return;
    }

    const container = document.getElementById('recaptcha-container');
    if (!container) return;

    // Check if already rendered and valid
    if (window.recaptchaWidgetId !== null && container.children.length > 0) {
        return;
    }

    // Clear container completely
    container.innerHTML = '';
    window.recaptchaRendered = false;
    window.recaptchaWidgetId = null;

    try {
        grecaptcha.ready(function() {
            try {
                window.recaptchaWidgetId = grecaptcha.render('recaptcha-container', {
                    'sitekey': '{{ $this->getRecaptchaSiteKey() }}',
                    'theme': document.documentElement.classList.contains('dark') ? 'dark' : 'light',
                    'callback': function(token) {
                        // Set token to hidden input (primary method)
                        const hiddenInput = document.getElementById('recaptcha-token-input');
                        if (hiddenInput) {
                            hiddenInput.value = token;
                            hiddenInput.dispatchEvent(new Event('input', { bubbles: true }));
                        }
                        // Also set via $wire (backup method)
                        if (typeof $wire !== 'undefined') {
                            $wire.set('form.recaptcha_token', token);
                        }
                    },
                    'expired-callback': function() {
                        if (typeof $wire !== 'undefined') {
                            $wire.set('form.recaptcha_token', '');
                        }
                    },
                    'error-callback': function() {
                        if (typeof $wire !== 'undefined') {
                            $wire.set('form.recaptcha_token', '');
                        }
                    }
                });
                window.recaptchaRendered = true;
            } catch (error) {
                // If already rendered error, try to get existing widget
                if (error.message && error.message.includes('already been rendered')) {
                    const widgets = container.querySelectorAll('[id^="rc-"]');
                    if (widgets.length > 0) {
                        window.recaptchaRendered = true;
                    }
                }
            }
        });
    } catch (error) {
        window.recaptchaRendered = false;
        window.recaptchaWidgetId = null;
    }
}

// Reload reCAPTCHA - completely destroy and recreate
window.reloadRecaptcha = function() {
    // Clear token first
    if (typeof $wire !== 'undefined') {
        $wire.set('form.recaptcha_token', '');
    }

    const wrapper = document.getElementById('recaptcha-wrapper');
    if (!wrapper) return;

    // Completely destroy old container and create new one
    wrapper.innerHTML = '<div id="recaptcha-container" wire:ignore></div>';

    // Reset state
    window.recaptchaRendered = false;
    window.recaptchaWidgetId = null;

    // Render fresh with small delay to ensure DOM is ready
    setTimeout(function() {
        window.renderRecaptcha();
    }, 100);
}

// Initialize on page load
window.renderRecaptcha();
</script>
@endscript
@endif

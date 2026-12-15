<?php

use App\Actions\ConfigureCeremonyStepManagerFactory;
use App\Actions\FindPasskeyToAuthenticate;
use App\Models\User;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyAuthenticationOptionsAction;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Models\Passkey;

return [

    /*
     * Master switch for passkey (WebAuthn) login. When false, the
     * /passkeys/* routes are not registered and the login page does
     * not show the passkey button.
     */
    'enabled' => env('PASSKEY_AUTH_ENABLED', false),

    /*
     * After a successful authentication attempt using a passkey
     * we'll redirect to this URL.
     */
    'redirect_to_after_login' => '/dashboard',

    /*
     * These class are responsible for performing core tasks regarding passkeys.
     * You can customize them by creating a class that extends the default, and
     * by specifying your custom class name here.
     */
    'actions' => [
        'generate_passkey_register_options' => GeneratePasskeyRegisterOptionsAction::class,
        'store_passkey' => StorePasskeyAction::class,
        'generate_passkey_authentication_options' => GeneratePasskeyAuthenticationOptionsAction::class,
        'find_passkey' => FindPasskeyToAuthenticate::class,
        'configure_ceremony_step_manager_factory' => ConfigureCeremonyStepManagerFactory::class,
    ],

    /*
     * Relying party IDs allowed to run ceremonies over plain HTTP — mirrors
     * the browser secure-context exception for loopback. Never add real
     * domains here; production traffic must stay HTTPS-only.
     */
    'secured_relying_party_ids' => array_filter(
        explode(',', env('PASSKEY_SECURED_RP_IDS', 'localhost,127.0.0.1'))
    ),

    /*
     * These properties will be used to generate the passkey.
     */
    'relying_party' => [
        'name' => config('app.name'),
        'id' => parse_url(config('app.url'), PHP_URL_HOST),
        'icon' => null,
    ],

    /*
     * The models used by the package.
     *
     * You can override this by specifying your own models
     */
    'models' => [
        'passkey' => Passkey::class,
        'authenticatable' => env('AUTH_MODEL', User::class),
    ],
];

<?php

namespace App\Actions;

use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Models\Passkey;

/**
 * Extends the package lookup so a passkey belonging to an inactive or
 * unapproved account cannot be used to log in. Mirrors the checks
 * EnsureUserIsActive / SocialAuthService enforce for other login paths.
 */
class FindPasskeyToAuthenticate extends FindPasskeyToAuthenticateAction
{
    public function execute(
        string $publicKeyCredentialJson,
        string $passkeyOptionsJson,
    ): ?Passkey {
        $passkey = parent::execute($publicKeyCredentialJson, $passkeyOptionsJson);

        return $this->isAuthenticatableAllowed($passkey) ? $passkey : null;
    }

    public function isAuthenticatableAllowed(?Passkey $passkey): bool
    {
        // EnsureUserIsActive also rejects pending/rejected accounts on the next
        // request; blocking here prevents the login session from being created at all.
        return (bool) ($passkey?->authenticatable?->is_active);
    }
}

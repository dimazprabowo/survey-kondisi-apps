<?php

namespace App\Services;

use App\Enums\UserApprovalStatus;
use App\Helpers\ConfigHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;

class SocialAuthService
{
    /**
     * Find existing user or create a new one from SSO Server data.
     *
     * The internal SSO Server is a trusted identity provider, so its users
     * bypass the public registration gates (deadline & approval workflow).
     */
    public function resolveSsoUser(array $ssoUser): User
    {
        if (empty($ssoUser['email']) || empty($ssoUser['name'])) {
            abort(403, 'Data user dari SSO Server tidak valid.');
        }

        $user = User::where('email', $ssoUser['email'])->first();

        if ($user) {
            $updateData = ['name' => $ssoUser['name']];

            if (! $user->email_verified_at) {
                $updateData['email_verified_at'] = now();
            }

            $user->update($updateData);
            $this->ensureDefaultRole($user);

            Log::info('SSO existing user updated', ['user_id' => $user->id]);

            return $user;
        }

        return $this->createExternalUser(
            name: $ssoUser['name'],
            email: $ssoUser['email'],
            markVerified: true,
            requiresApproval: false,
            role: 'user',
        );
    }

    /**
     * Resolve a Google OAuth profile to a local user.
     *
     * Unlike the internal SSO, Google sign-in is a public self-serve channel,
     * so account creation only happens on explicit registration intent:
     * - login intent ($registerIntent = false): resolves existing accounts
     *   (matched by google_id or email) and returns null for unknown profiles —
     *   a login attempt never creates an account
     * - register intent: NEW accounts respect the registration gates —
     *   returns null when registration is closed, creates a pending/inactive
     *   user when approval is required, an approved/active user otherwise
     *
     * Existing accounts are always resolved regardless of intent or
     * registration state — the active check stays in the controller.
     */
    public function resolveGoogleUser(SocialiteUser $googleUser, bool $registerIntent = false): ?User
    {
        $email = $googleUser->getEmail();
        $googleId = $googleUser->getId();
        $name = $googleUser->getName() ?: $googleUser->getNickname() ?: $email;

        if (empty($email) || empty($googleId)) {
            abort(403, 'Data akun Google tidak valid.');
        }

        $user = User::where('google_id', $googleId)->first()
            ?? User::where('email', $email)->first();

        if ($user) {
            $updateData = ['google_id' => $googleId];

            if ($googleUser->getName() && $googleUser->getName() !== $user->name) {
                $updateData['name'] = $googleUser->getName();
            }

            if (! $user->email_verified_at && $this->isGoogleEmailVerified($googleUser)) {
                $updateData['email_verified_at'] = now();
            }

            $user->update($updateData);

            if ($user->is_active) {
                $this->ensureDefaultRole($user);
            }

            Log::info('Google login: existing user resolved', ['user_id' => $user->id]);

            return $user;
        }

        // A login attempt for an unknown Google account must not create one —
        // registration has to be initiated explicitly from the register page.
        if (! $registerIntent) {
            Log::info('Google login rejected: account not registered', ['email' => $email]);

            return null;
        }

        if (! ConfigHelper::isRegistrationOpen()) {
            Log::info('Google registration rejected: registration closed', ['email' => $email]);

            return null;
        }

        $requiresApproval = ConfigHelper::isRegistrationApprovalRequired();

        return $this->createExternalUser(
            name: $name,
            email: $email,
            markVerified: $this->isGoogleEmailVerified($googleUser),
            requiresApproval: $requiresApproval,
            role: ConfigHelper::getDefaultRegistrationRole(),
            googleId: $googleId,
        );
    }

    /**
     * Whether Google reports the account's email as verified.
     * Only verified Google emails may mark a local account as verified.
     */
    private function isGoogleEmailVerified(SocialiteUser $googleUser): bool
    {
        return ! empty($googleUser->user['email_verified']);
    }

    /**
     * Create a new local user from external identity data.
     */
    private function createExternalUser(
        string $name,
        string $email,
        bool $markVerified,
        bool $requiresApproval,
        string $role,
        ?string $googleId = null,
    ): User {
        return DB::transaction(function () use ($name, $email, $markVerified, $requiresApproval, $role, $googleId) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'google_id' => $googleId,
                'password' => bcrypt(Str::random(32)),
                'email_verified_at' => $markVerified ? now() : null,
                'is_active' => ! $requiresApproval,
                'approval_status' => $requiresApproval
                    ? UserApprovalStatus::Pending->value
                    : UserApprovalStatus::Approved->value,
            ]);

            // Pending users get their role only after admin approval
            // (mirrors UserService::approveUser / Register::register)
            if (! $requiresApproval) {
                $user->assignRole($role);
            }

            Log::info('External auth: new user created', [
                'user_id' => $user->id,
                'email' => $user->email,
                'pending_approval' => $requiresApproval,
            ]);

            return $user;
        });
    }

    /**
     * Ensure the user has at least one role (backfill for legacy accounts).
     */
    private function ensureDefaultRole(User $user): void
    {
        if (! $user->roles()->exists()) {
            $user->assignRole('user');
        }
    }
}

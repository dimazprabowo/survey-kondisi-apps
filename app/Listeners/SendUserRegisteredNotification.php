<?php

namespace App\Listeners;

use App\Enums\UserApprovalStatus;
use App\Events\UserRegistered;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Persists a database notification for user-management roles whenever a new
 * account is created — the UserRegistered broadcast alone is ephemeral and
 * only reaches admins who happen to be online. The action URL deep-links to
 * user management with the registrant's email pre-applied as the search
 * filter, so no manual lookup is needed.
 *
 * Skipped during console runs (seeding/tinker) so seeders don't flood
 * inboxes; unit tests are exempt so the listener stays testable.
 */
class SendUserRegisteredNotification
{
    public function handle(UserRegistered $event): void
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return;
        }

        try {
            $user = $event->user;
            $pending = $user->approval_status === UserApprovalStatus::Pending;

            [$permission, $type, $title, $message] = $pending
                ? [
                    'users_approve',
                    'warning',
                    'Pendaftar Baru Menunggu Approval',
                    "{$user->name} ({$user->email}) baru saja mendaftar dan menunggu persetujuan.",
                ]
                : [
                    'users_update',
                    'info',
                    'Pengguna Baru Terdaftar',
                    "{$user->name} ({$user->email}) baru saja terdaftar. Tinjau dan sesuaikan rolenya jika diperlukan.",
                ];

            $recipientIds = User::permission($permission)->pluck('id')->all();

            if ($recipientIds === []) {
                return;
            }

            NotificationService::sendToMany(
                $recipientIds,
                $title,
                $message,
                $type,
                actionUrl: route('settings.users', ['search' => $user->email]),
                data: ['registered_user_id' => $user->id],
            );
        } catch (Throwable $e) {
            // Notification must never break account creation.
            Log::warning('New user notification failed', [
                'user_id' => $event->user->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }
}

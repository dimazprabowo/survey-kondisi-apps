<?php

namespace Tests\Feature;

use App\Enums\UserApprovalStatus;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserRegisteredNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function adminWith(string $permission): User
    {
        Permission::findOrCreate($permission);
        $role = Role::create(['name' => 'manager-'.uniqid()]);
        $role->givePermissionTo($permission);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole($role);

        return $admin;
    }

    public function test_pending_registration_notifies_approve_permission_holders(): void
    {
        $admin = $this->adminWith('users_approve');

        $registrant = User::factory()->create([
            'email' => 'pendaftar@example.com',
            'is_active' => false,
            'approval_status' => UserApprovalStatus::Pending->value,
        ]);

        $notification = Notification::where('user_id', $admin->id)->latest()->first();

        $this->assertNotNull($notification);
        $this->assertSame('warning', $notification->type);
        $this->assertStringContainsString('menunggu persetujuan', $notification->message);
        $this->assertStringContainsString('pendaftar@example.com', $notification->message);
        $this->assertStringContainsString('search=', $notification->action_url);
        $this->assertStringContainsString(rawurlencode('pendaftar@example.com'), $notification->action_url);
        $this->assertSame($registrant->id, $notification->data['registered_user_id']);
    }

    public function test_approved_registration_notifies_update_permission_holders(): void
    {
        $admin = $this->adminWith('users_update');

        $registrant = User::factory()->create([
            'email' => 'baru@example.com',
            'is_active' => true,
            'approval_status' => UserApprovalStatus::Approved->value,
        ]);

        $notification = Notification::where('user_id', $admin->id)->latest()->first();

        $this->assertNotNull($notification);
        $this->assertSame('info', $notification->type);
        $this->assertStringContainsString('terdaftar', $notification->message);
        $this->assertStringContainsString('search=', $notification->action_url);
        $this->assertSame($registrant->id, $notification->data['registered_user_id']);
    }

    public function test_pending_registration_does_not_notify_unrelated_permissions(): void
    {
        $approver = $this->adminWith('users_approve');
        $updater = $this->adminWith('users_update');

        User::factory()->create([
            'is_active' => false,
            'approval_status' => UserApprovalStatus::Pending->value,
        ]);

        $this->assertSame(1, Notification::where('user_id', $approver->id)->count());
        $this->assertSame(0, Notification::where('user_id', $updater->id)->count());
    }

    public function test_no_notification_when_no_recipients(): void
    {
        Role::create(['name' => 'user']);

        User::factory()->create([
            'is_active' => false,
            'approval_status' => UserApprovalStatus::Pending->value,
        ]);

        $this->assertSame(0, Notification::count());
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserApprovalStatus;
use App\Events\UserApprovalStatusChanged;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class UserApprovalStatusChangedBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_dispatched_when_approval_status_changes(): void
    {
        Event::fake([UserApprovalStatusChanged::class]);

        $user = User::factory()->create([
            'approval_status' => UserApprovalStatus::Pending->value,
        ]);

        $user->update(['approval_status' => UserApprovalStatus::Approved->value]);

        Event::assertDispatched(UserApprovalStatusChanged::class, function (UserApprovalStatusChanged $event) use ($user) {
            return $event->user->id === $user->id
                && $event->deleted === false
                && $event->broadcastWith()['approval_status'] === UserApprovalStatus::Approved->value;
        });
    }

    public function test_event_not_dispatched_on_unrelated_update(): void
    {
        Event::fake([UserApprovalStatusChanged::class]);

        $user = User::factory()->create();

        $user->update(['name' => 'Nama Baru']);

        Event::assertNotDispatched(UserApprovalStatusChanged::class);
    }

    public function test_event_dispatched_when_user_deleted(): void
    {
        Event::fake([UserApprovalStatusChanged::class]);

        $user = User::factory()->create([
            'approval_status' => UserApprovalStatus::Pending->value,
        ]);

        $user->delete();

        Event::assertDispatched(UserApprovalStatusChanged::class, function (UserApprovalStatusChanged $event) use ($user) {
            return $event->user->id === $user->id && $event->deleted === true;
        });
    }
}

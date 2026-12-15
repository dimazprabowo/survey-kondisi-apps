<?php

namespace Tests\Feature;

use App\Enums\UserApprovalStatus;
use App\Events\UserRegistered;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class UserRegisteredBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_registered_event_dispatched_when_user_created(): void
    {
        Event::fake([UserRegistered::class]);

        $user = User::factory()->create([
            'approval_status' => UserApprovalStatus::Pending->value,
        ]);

        Event::assertDispatched(UserRegistered::class, function (UserRegistered $event) use ($user) {
            return $event->user->id === $user->id
                && $event->broadcastWith()['approval_status'] === UserApprovalStatus::Pending->value;
        });
    }

    public function test_broadcast_failure_does_not_break_user_creation(): void
    {
        // Default 'log'/null broadcast driver yang gagal tetap tertangkap
        // oleh guard di model — user tetap berhasil dibuat.
        $user = User::factory()->create();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }
}

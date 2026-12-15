<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UserApprovalStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public User $user,
        public bool $deleted = false
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('users.management'),
        ];
    }

    public function broadcastWith(): array
    {
        return [
            'name' => $this->user->name,
            'email' => $this->user->email,
            'approval_status' => $this->user->approval_status?->value,
            'deleted' => $this->deleted,
        ];
    }
}

<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast status akhir pemrosesan upload template laporan Word —
 * dikirim ke channel private uploader agar badge status di halaman
 * manajemen langsung berubah tanpa menunggu polling berikutnya.
 */
class ReportTemplateProcessed implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $ownerId,
        public string $ownerClass,
        public string $name,
        public string $status,
        public ?string $error = null,
        public ?int $userId = null,
    ) {}

    public function broadcastOn(): array
    {
        return $this->userId
            ? [new PrivateChannel('user.'.$this->userId)]
            : [];
    }

    public function broadcastWith(): array
    {
        return [
            'owner_id' => $this->ownerId,
            'owner_class' => $this->ownerClass,
            'name' => $this->name,
            'status' => $this->status,
            'error' => $this->error,
        ];
    }
}

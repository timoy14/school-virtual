<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class ChatMessageDeleted implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public int $roomId, public int $id) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("room.{$this->roomId}")];
    }

    public function broadcastAs(): string
    {
        return 'chat.deleted';
    }

    /** @return array{id:int} */
    public function broadcastWith(): array
    {
        return ['id' => $this->id];
    }
}

<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class HandChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    /** @param array<int, array{user_id:int,name:string,raised_at:string}> $hands */
    public function __construct(public int $roomId, public array $hands) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("room.{$this->roomId}")];
    }

    public function broadcastAs(): string
    {
        return 'hand.changed';
    }

    /** @return array{hands: array<int, array{user_id:int,name:string,raised_at:string}>} */
    public function broadcastWith(): array
    {
        return ['hands' => $this->hands];
    }
}

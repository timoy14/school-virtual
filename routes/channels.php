<?php

use App\Models\Room;
use App\Services\RoomAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('room.{roomId}', function ($user, $roomId) {
    $room = Room::find($roomId);

    return $room !== null
        && app(RoomAccess::class)->check($user, $room, CarbonImmutable::now())->allowed;
});

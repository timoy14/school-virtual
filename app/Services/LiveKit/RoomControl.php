<?php

namespace App\Services\LiveKit;

interface RoomControl
{
    public function removeParticipant(string $room, string $identity): void;

    /** Mute the participant's microphone track; a no-op when they publish none. */
    public function muteParticipant(string $room, string $identity): void;
}

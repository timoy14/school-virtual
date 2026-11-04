<?php

namespace App\Services\LiveKit;

interface RoomControl
{
    public function removeParticipant(string $room, string $identity): void;

    /** Mute the participant's microphone track; a no-op when they publish none. */
    public function muteParticipant(string $room, string $identity): void;

    /**
     * Participants currently connected to the room (an absent room has none).
     *
     * @return list<array{identity: string, sid: string, joined_at: int, metadata: ?string}>
     *
     * @throws LiveKitNotConfigured
     */
    public function listParticipants(string $room): array;
}

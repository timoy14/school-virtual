<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Room;
use App\Models\User;
use App\Services\RoomAccess;
use Carbon\CarbonImmutable;
use Throwable;

trait ChecksRoomAccess
{
    /** Aborts 403 unless the user may be in the room right now. */
    protected function ensureAllowed(User $user, Room $room): void
    {
        abort_unless(app(RoomAccess::class)->check($user, $room, CarbonImmutable::now())->allowed, 403);
    }

    /** Rostered teacher of the room, or the principal. */
    protected function canModerate(User $user, Room $room): bool
    {
        return $user->isPrincipal() || app(RoomAccess::class)->isRosteredTeacher($user, $room);
    }

    /** The write is already persisted; a broadcast outage must not turn it into a 500. */
    protected function broadcastSafely(callable $dispatch): void
    {
        try {
            $dispatch();
        } catch (Throwable $e) {
            report($e);
        }
    }
}

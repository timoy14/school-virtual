<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use Carbon\CarbonImmutable;

class RoomAccess
{
    public function check(User $user, Room $room, CarbonImmutable $at, ?RoomSchedule $schedule = null): AccessResult
    {
        if ($user->status !== UserStatus::Active) {
            return AccessResult::deny('inactive');
        }

        $isTeacher = $this->isRosteredTeacher($user, $room);

        if ($isTeacher) {
            return $this->withCapacity($user, $room, observer: false, isTeacher: true);
        }

        if ($user->isPrincipal()) {
            return AccessResult::allow(observer: true);
        }

        if (! $this->isRosteredStudent($user, $room)) {
            return AccessResult::deny('not_assigned');
        }

        if (($schedule ?? new RoomSchedule($room))->currentWindow($at) === null) {
            return AccessResult::deny('locked');
        }

        return $this->withCapacity($user, $room, observer: false);
    }

    public function isRosteredTeacher(User $user, Room $room): bool
    {
        return $room->teachers()->where('users.id', $user->id)->exists();
    }

    public function isRosteredStudent(User $user, Room $room): bool
    {
        return $room->students()->where('users.id', $user->id)->exists();
    }

    /** Rostered teacher of the room, or the principal. */
    public function canModerate(User $user, Room $room): bool
    {
        return $user->isPrincipal() || $this->isRosteredTeacher($user, $room);
    }

    private function withCapacity(User $user, Room $room, bool $observer, bool $isTeacher = false): AccessResult
    {
        $open = RoomPresence::query()->where('room_id', $room->id)->open()->where('observer', false);

        $alreadyPresent = (clone $open)->where('user_id', $user->id)->exists();
        $count = (clone $open)->distinct()->count('user_id');

        if (! $alreadyPresent && $count >= Room::CAPACITY) {
            return AccessResult::deny('full', $isTeacher);
        }

        return AccessResult::allow($observer, $isTeacher);
    }
}

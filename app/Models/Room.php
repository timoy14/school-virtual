<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property int $owner_id
 * @property array<int, int> $weekdays ISO weekdays, 1=Mon..7=Sun
 * @property string $start_time
 * @property string $end_time
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string $livekit_name
 */
#[Fillable(['name', 'weekdays', 'start_time', 'end_time', 'starts_on', 'ends_on'])]
class Room extends Model
{
    public const CAPACITY = 11;

    protected function casts(): array
    {
        return [
            'weekdays' => 'array',
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
        ];
    }

    /** The principal or the room's owner may edit/cancel/delete it. */
    public function isManagedBy(User $user): bool
    {
        return $user->isPrincipal() || $this->owner_id === $user->id;
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** Current teachers (roster rows not removed). */
    public function teachers(): BelongsToMany
    {
        return $this->roster('teacher')->wherePivotNull('removed_on');
    }

    /** Current students: used for access, capacity and the UI. */
    public function students(): BelongsToMany
    {
        return $this->roster('student')->wherePivotNull('removed_on');
    }

    /**
     * Every student membership period, removed ones included (a student re-added after removal
     * appears once per period). For attendance history only.
     */
    public function studentsIncludingRemoved(): BelongsToMany
    {
        return $this->roster('student');
    }

    private function roster(string $role): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'room_user')
            ->wherePivot('role', $role)->withPivot('added_on', 'removed_on')->withTimestamps();
    }

    public function cancellations(): HasMany
    {
        return $this->hasMany(RoomCancellation::class);
    }

    public function presences(): HasMany
    {
        return $this->hasMany(RoomPresence::class);
    }

    public function hasAttendance(): bool
    {
        return $this->presences()->exists();
    }
}

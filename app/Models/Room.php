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

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'room_user')
            ->wherePivot('role', 'teacher')->withPivot('added_on')->withTimestamps();
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'room_user')
            ->wherePivot('role', 'student')->withPivot('added_on')->withTimestamps();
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

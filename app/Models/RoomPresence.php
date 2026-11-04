<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $room_id
 * @property int $user_id
 * @property string $livekit_identity
 * @property string|null $livekit_sid
 * @property Carbon $joined_at
 * @property Carbon|null $left_at
 * @property bool $observer
 */
#[Fillable(['room_id', 'user_id', 'livekit_identity', 'livekit_sid', 'joined_at', 'left_at', 'observer'])]
class RoomPresence extends Model
{
    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'left_at' => 'datetime',
            'observer' => 'boolean',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param  Builder<RoomPresence>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('left_at');
    }
}

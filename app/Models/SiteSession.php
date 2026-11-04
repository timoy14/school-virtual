<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $session_key
 * @property Carbon $logged_in_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $logged_out_at
 * @property string|null $ended_by
 */
#[Fillable(['user_id', 'session_key', 'logged_in_at', 'last_seen_at', 'logged_out_at', 'ended_by'])]
class SiteSession extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'logged_in_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'logged_out_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

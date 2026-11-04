<?php

namespace App\Models;

use App\Enums\Role;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $first_name
 * @property string $last_name
 * @property string $full_name
 * @property string|null $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property Role $role
 * @property UserStatus $status
 * @property Carbon|null $deactivated_at
 * @property string|null $student_id
 * @property int|null $head_teacher_id
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['first_name', 'last_name', 'email', 'password', 'role', 'status', 'student_id', 'head_teacher_id'])]
#[Appends(['full_name'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'role' => Role::class,
            'status' => UserStatus::class,
            'deactivated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Every status change keeps deactivated_at in step (attendance stops counting from it).
        static::saving(function (User $user) {
            if ($user->isDirty('status') && ! $user->isDirty('deactivated_at')) {
                $user->deactivated_at = $user->status === UserStatus::Deactivated ? now() : null;
            }
        });
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(fn () => trim("{$this->first_name} {$this->last_name}"));
    }

    public function headTeacher(): BelongsTo
    {
        return $this->belongsTo(self::class, 'head_teacher_id');
    }

    public function teachersUnder(): HasMany
    {
        return $this->hasMany(self::class, 'head_teacher_id');
    }

    /** Teachers linked to this student. */
    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'student_teacher', 'student_id', 'teacher_id')->withTimestamps();
    }

    /** Students linked to this teacher. */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'student_teacher', 'teacher_id', 'student_id')->withTimestamps();
    }

    public function scopeRole(Builder $query, Role $role): void
    {
        $query->where('role', $role->value);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('status', UserStatus::Active->value);
    }

    public function isPrincipal(): bool
    {
        return $this->role === Role::Principal;
    }

    public function isHeadTeacher(): bool
    {
        return $this->role === Role::HeadTeacher;
    }

    public function teaches(): bool
    {
        return $this->role->teaches();
    }

    public function isStudent(): bool
    {
        return $this->role === Role::Student;
    }
}

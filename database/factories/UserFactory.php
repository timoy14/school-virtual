<?php

namespace Database\Factories;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'role' => Role::Teacher,
            'status' => UserStatus::Active,
            'remember_token' => Str::random(10),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }

    public function principal(): static
    {
        return $this->state(['role' => Role::Principal]);
    }

    public function headTeacher(): static
    {
        return $this->state(['role' => Role::HeadTeacher]);
    }

    public function teacher(): static
    {
        return $this->state(['role' => Role::Teacher]);
    }

    public function student(): static
    {
        return $this->state(fn () => [
            'role' => Role::Student,
            'student_id' => fake()->unique()->numerify('S-######'),
            'email' => null,
            'email_verified_at' => null,
        ]);
    }

    public function pending(): static
    {
        return $this->state(['status' => UserStatus::Pending]);
    }

    public function deactivated(): static
    {
        return $this->state(['status' => UserStatus::Deactivated]);
    }
}

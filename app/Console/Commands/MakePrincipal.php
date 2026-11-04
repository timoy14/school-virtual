<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('school:make-principal {email} {first} {last}')]
#[Description('Create an active principal account')]
class MakePrincipal extends Command
{
    public function handle(): int
    {
        $email = strtolower($this->argument('email'));

        if (User::where('email', $email)->exists()) {
            $this->error("A user with email {$email} already exists.");

            return self::FAILURE;
        }

        $password = $this->secret('Password');

        if (! is_string($password) || strlen($password) < 8) {
            $this->error('Password must be at least 8 characters.');

            return self::FAILURE;
        }

        User::create([
            'email' => $email,
            'first_name' => $this->argument('first'),
            'last_name' => $this->argument('last'),
            'password' => $password,
            'role' => Role::Principal,
            'status' => UserStatus::Active,
        ]);

        $this->info("Principal {$email} created.");

        return self::SUCCESS;
    }
}

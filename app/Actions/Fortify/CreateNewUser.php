<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    /**
     * Validate and create a newly registered (pending) student.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        $input['student_id'] = trim((string) ($input['student_id'] ?? ''));

        Validator::make($input, [
            'student_id' => ['required', 'string', 'max:255', Rule::unique(User::class, 'student_id')],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'teacher_id' => [
                'required',
                'integer',
                Rule::exists(User::class, 'id')
                    ->whereIn('role', [Role::Teacher->value, Role::HeadTeacher->value])
                    ->where('status', UserStatus::Active->value),
            ],
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input) {
            $student = User::create([
                'student_id' => $input['student_id'],
                'first_name' => $input['first_name'],
                'last_name' => $input['last_name'],
                'password' => $input['password'],
                'role' => Role::Student,
                'status' => UserStatus::Pending,
            ]);

            $student->teachers()->attach($input['teacher_id']);

            return $student;
        });
    }
}

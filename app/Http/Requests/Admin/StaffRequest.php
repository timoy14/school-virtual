<?php

namespace App\Http\Requests\Admin;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isPrincipal() ?? false;
    }

    protected function prepareForValidation(): void
    {
        // Login lowercases the email it looks up, so stored emails must be lowercase too.
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var User|null $staff */
        $staff = $this->route('user');

        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($staff?->id)],
            'password' => [$staff ? 'nullable' : 'required', 'string', Password::defaults()],
            'role' => ['required', Rule::in([Role::Teacher->value, Role::HeadTeacher->value])],
            'head_teacher_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('role', Role::HeadTeacher->value),
                Rule::notIn($staff ? [$staff->id] : []),
            ],
        ];
    }
}

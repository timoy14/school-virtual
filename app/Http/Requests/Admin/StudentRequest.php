<?php

namespace App\Http\Requests\Admin;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Hierarchy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user || ! ($user->isPrincipal() || $user->teaches())) {
            return false;
        }

        /** @var User|null $student */
        $student = $this->route('student');
        if ($student) {
            if (! $student->isStudent()) {
                abort(404);
            }
            if (! app(Hierarchy::class)->canManageStudent($user, $student)) {
                return false;
            }
            // Only head teachers and the principal may change teacher links.
            if ($this->has('teacher_ids') && ! ($user->isPrincipal() || $user->isHeadTeacher())) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var User|null $student */
        $student = $this->route('student');
        $assignable = app(Hierarchy::class)->assignableTeacherIds($this->user())->all();

        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'student_id' => [$student ? 'sometimes' : 'required', 'string', 'max:50', Rule::unique('users', 'student_id')->ignore($student?->id)],
            'password' => [$student ? 'nullable' : 'required', 'string', Password::defaults()],
            'teacher_ids' => [$student ? 'sometimes' : 'required', 'array', 'min:1'],
            'teacher_ids.*' => [
                'integer',
                Rule::in($assignable),
                Rule::exists('users', 'id')
                    ->whereIn('role', [Role::Teacher->value, Role::HeadTeacher->value])
                    ->where('status', UserStatus::Active->value),
            ],
        ];
    }
}

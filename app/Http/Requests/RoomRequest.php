<?php

namespace App\Http\Requests;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Room;
use App\Models\User;
use App\Services\Hierarchy;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user || ! ($user->isPrincipal() || $user->teaches())) {
            return false;
        }

        /** @var Room|null $room */
        $room = $this->route('room');

        return ! $room || $user->isPrincipal() || $room->owner_id === $user->id;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $viewer = $this->user();
        $hierarchy = app(Hierarchy::class);
        /** @var Room|null $room */
        $room = $this->route('room');
        $owner = $this->resolveOwner();

        $activeTeacher = Rule::exists('users', 'id')
            ->whereIn('role', [Role::Teacher->value, Role::HeadTeacher->value])
            ->where('status', UserStatus::Active->value);

        $rosterIds = $room ? $room->students()->pluck('users.id')->all() : [];
        $rosterTeacherIds = $room ? $room->teachers()->pluck('users.id')->all() : [];

        return [
            'name' => ['required', 'string', 'max:255'],
            'owner_id' => [
                Rule::requiredIf(! $room && $viewer->isPrincipal()),
                'integer',
                $activeTeacher,
            ],
            'weekdays' => ['required', 'array', 'min:1'],
            'weekdays.*' => ['integer', 'between:1,7'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'co_teacher_ids' => ['present', 'array'],
            'co_teacher_ids.*' => [
                'integer',
                'distinct',
                Rule::in(array_merge($hierarchy->assignableTeacherIds($viewer)->all(), $rosterTeacherIds)),
                Rule::exists('users', 'id')
                    ->whereIn('role', [Role::Teacher->value, Role::HeadTeacher->value])
                    ->where(fn ($q) => $q->where('status', UserStatus::Active->value)->orWhereIn('id', $rosterTeacherIds)),
                Rule::notIn([$owner?->id]),
            ],
            'student_ids' => ['present', 'array'],
            'student_ids.*' => [
                'integer',
                'distinct',
                Rule::in($this->studentScope($owner)->merge($rosterIds)->all()),
                Rule::exists('users', 'id')
                    ->where('role', Role::Student->value)
                    ->where(fn ($q) => $q->where('status', UserStatus::Active->value)->orWhereIn('id', $rosterIds)),
            ],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $total = 1 + count(Arr::wrap($this->input('co_teacher_ids', []))) + count(Arr::wrap($this->input('student_ids', [])));
            if ($total > Room::CAPACITY) {
                $validator->errors()->add('student_ids', 'A room can hold at most '.Room::CAPACITY.' people including teachers.');
            }
        }];
    }

    /** The room's owner: fixed on update; on create the viewer, or the principal's pick. */
    public function resolveOwner(): ?User
    {
        /** @var Room|null $room */
        $room = $this->route('room');
        if ($room) {
            return $room->owner;
        }
        if ($this->user()->isPrincipal()) {
            return is_numeric($this->input('owner_id')) ? User::find($this->input('owner_id')) : null;
        }

        return $this->user();
    }

    /** @return Collection<int, int> */
    private function studentScope(?User $owner)
    {
        $viewer = $this->user();
        if (! $viewer->isPrincipal()) {
            return app(Hierarchy::class)->manageableStudentIds($viewer);
        }

        $teacherIds = collect(Arr::wrap($this->input('co_teacher_ids', [])))->filter(fn ($id) => is_numeric($id))->push($owner?->id)->filter();

        return DB::table('student_teacher')->whereIn('teacher_id', $teacherIds)
            ->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values();
    }
}

<?php

namespace App\Http\Requests;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Room;
use App\Models\User;
use App\Services\Hierarchy;
use Carbon\CarbonImmutable;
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
            // Only the principal picks the owner (on create, and to reassign on update). Keeping
            // the current owner is always allowed, even if they have since been deactivated.
            'owner_id' => array_values(array_filter([
                Rule::requiredIf(! $room && $viewer->isPrincipal()),
                'nullable',
                'integer',
                $room && (string) $this->input('owner_id') === (string) $room->owner_id ? null : $activeTeacher,
            ])),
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
            // Deactivated students may stay rostered (history) but don't take a seat.
            $studentIds = collect(Arr::wrap($this->input('student_ids', [])))->filter(fn ($id) => is_numeric($id));
            $activeStudents = User::query()->whereIn('id', $studentIds->all())->active()->count();
            $total = 1 + count(Arr::wrap($this->input('co_teacher_ids', []))) + $activeStudents;
            if ($total > Room::CAPACITY) {
                $validator->errors()->add('student_ids', 'A room can hold at most '.Room::CAPACITY.' people including teachers.');
            }

            /** @var Room|null $room */
            $room = $this->route('room');
            if ($room && $room->hasAttendance()) {
                $this->protectAttendedSchedule($validator, $room);
            }
        }];
    }

    /** Past attendance is computed from the schedule, so an attended room's schedule is frozen. */
    private function protectAttendedSchedule(Validator $validator, Room $room): void
    {
        $locked = 'This room already has attendance. End it and create a new room to change its schedule.';
        $weekdays = collect(Arr::wrap($this->input('weekdays', [])))
            ->filter(fn ($d) => is_numeric($d))->map(fn ($d) => (int) $d)->unique()->sort()->values()->all();

        $changed = [
            'start_time' => $this->input('start_time') !== substr($room->start_time, 0, 5),
            'end_time' => $this->input('end_time') !== substr($room->end_time, 0, 5),
            'weekdays' => $weekdays !== array_values($room->weekdays),
            'starts_on' => $this->input('starts_on') !== $room->starts_on->toDateString(),
        ];
        foreach (array_keys(array_filter($changed)) as $field) {
            $validator->errors()->add($field, $locked);
        }

        $lastAttended = $room->presences()->max('joined_at');
        $lastDay = CarbonImmutable::parse($lastAttended)->setTimezone(config('app.timezone'))->toDateString();
        if (is_string($this->input('ends_on')) && $this->input('ends_on') < $lastDay) {
            $validator->errors()->add('ends_on', "The end date can't be before the last day with attendance ({$lastDay}).");
        }
    }

    /**
     * The room's owner. The principal's pick when given (create or reassign); otherwise the
     * current owner on update, or the viewer on create.
     */
    public function resolveOwner(): ?User
    {
        /** @var Room|null $room */
        $room = $this->route('room');
        if ($this->user()->isPrincipal() && is_numeric($this->input('owner_id'))) {
            return User::find($this->input('owner_id'));
        }
        if ($room) {
            return $room->owner;
        }

        return $this->user()->isPrincipal() ? null : $this->user();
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

<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for who can see and manage whom.
 * Does not filter by status: pending students count as linked to their chosen
 * teacher and deactivated users stay visible. Callers filter as needed.
 */
class Hierarchy
{
    /** @return Collection<int, int> */
    public function visibleUserIds(User $viewer): Collection
    {
        return match ($viewer->role) {
            Role::Principal => User::query()->pluck('id')->map(fn ($id) => (int) $id),
            Role::HeadTeacher, Role::Teacher => $this->assignableTeacherIds($viewer)
                ->merge($this->manageableStudentIds($viewer))
                ->unique()->values(),
            default => collect([$viewer->id]),
        };
    }

    public function canViewAttendanceOf(User $viewer, User $target): bool
    {
        if ($viewer->is($target)) {
            return true;
        }

        if ($viewer->isStudent()) {
            return false;
        }

        if ($viewer->isPrincipal()) {
            return true;
        }

        // Teachers never see other teachers; head teachers never see the
        // principal or other head teachers.
        if ($viewer->role === Role::Teacher && $target->teaches()) {
            return false;
        }
        if ($viewer->isHeadTeacher() && ($target->isPrincipal() || $target->isHeadTeacher())) {
            return false;
        }

        return $this->visibleUserIds($viewer)->contains($target->id);
    }

    /** @return Collection<int, int> */
    public function manageableStudentIds(User $viewer): Collection
    {
        if ($viewer->isPrincipal()) {
            return $this->ids(User::query()->role(Role::Student));
        }

        if (! $viewer->teaches()) {
            return collect();
        }

        $teacherIds = $this->assignableTeacherIds($viewer);

        return DB::table('student_teacher')
            ->whereIn('teacher_id', $teacherIds)
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->unique()->values();
    }

    /** @return Collection<int, int> */
    public function assignableTeacherIds(User $viewer): Collection
    {
        if ($viewer->isPrincipal()) {
            return $this->ids(User::query()->whereIn('role', [Role::Teacher->value, Role::HeadTeacher->value]));
        }

        if ($viewer->isHeadTeacher()) {
            return $this->ids(User::query()->role(Role::Teacher)->where('head_teacher_id', $viewer->id))
                ->prepend($viewer->id)->unique()->values();
        }

        return $viewer->role === Role::Teacher ? collect([$viewer->id]) : collect();
    }

    public function canManageStudent(User $viewer, User $student): bool
    {
        return $student->isStudent()
            && $this->manageableStudentIds($viewer)->contains($student->id);
    }

    /** @return Collection<int, int> */
    private function ids($query): Collection
    {
        return $query->pluck('id')->map(fn ($id) => (int) $id)->values();
    }
}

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
    /** @var array<string, array<int, Collection<int, int>>> results memoized per method and viewer id (bound as scoped: one request) */
    private array $memo = [];

    /** Drop memoized lookups; called at the start of every routed request. */
    public function flush(): void
    {
        $this->memo = [];
    }

    /** @return Collection<int, int> */
    public function visibleUserIds(User $viewer): Collection
    {
        return $this->memo[__FUNCTION__][$viewer->id] ??= match ($viewer->role) {
            Role::Principal => User::query()->pluck('id')->map(fn ($id) => (int) $id),
            Role::HeadTeacher, Role::Teacher => $this->assignableTeacherIds($viewer)
                ->merge($this->manageableStudentIds($viewer))
                ->unique()->values(),
            default => collect([$viewer->id]),
        };
    }

    /** @param  Collection<int, int>|null  $visible  the viewer's already computed visibleUserIds, to avoid recomputing */
    public function canViewAttendanceOf(User $viewer, User $target, ?Collection $visible = null): bool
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

        if (! $this->roleAllowsAttendance($viewer, $target)) {
            return false;
        }

        return ($visible ?? $this->visibleUserIds($viewer))->contains($target->id);
    }

    /**
     * Users whose attendance the viewer may see (themselves included), loaded in one pass.
     *
     * @return Collection<int, User>
     */
    public function attendanceVisibleUsers(User $viewer): Collection
    {
        return User::query()->whereIn('id', $this->visibleUserIds($viewer)->all())->get()
            ->filter(fn (User $u) => $u->is($viewer) || $viewer->isPrincipal() || $this->roleAllowsAttendance($viewer, $u))
            ->values();
    }

    /** Role rules: teachers never see other teachers; head teachers never see the principal or other head teachers. */
    private function roleAllowsAttendance(User $viewer, User $target): bool
    {
        if ($viewer->role === Role::Teacher && $target->teaches()) {
            return false;
        }

        return ! ($viewer->isHeadTeacher() && ($target->isPrincipal() || $target->isHeadTeacher()));
    }

    /** @return Collection<int, int> */
    public function manageableStudentIds(User $viewer): Collection
    {
        return $this->memo[__FUNCTION__][$viewer->id] ??= $this->loadManageableStudentIds($viewer);
    }

    /** @return Collection<int, int> */
    private function loadManageableStudentIds(User $viewer): Collection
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
        return $this->memo[__FUNCTION__][$viewer->id] ??= $this->loadAssignableTeacherIds($viewer);
    }

    /** @return Collection<int, int> */
    private function loadAssignableTeacherIds(User $viewer): Collection
    {
        if ($viewer->isPrincipal()) {
            return $this->ids(User::query()->whereIn('role', Role::teachingValues()));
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

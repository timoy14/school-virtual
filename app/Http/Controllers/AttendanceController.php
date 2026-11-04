<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Exports\AttendanceExport;
use App\Exports\LoginHistoryExport;
use App\Models\Room;
use App\Models\SiteSession;
use App\Models\User;
use App\Services\AttendanceFilters;
use App\Services\AttendanceReport;
use App\Services\Hierarchy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttendanceController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private AttendanceReport $report, private Hierarchy $hierarchy) {}

    public function index(Request $request): Response
    {
        $viewer = $request->user();
        $f = $this->filters($request);
        $tab = $request->query('tab') === 'logins' ? 'logins' : 'rooms';

        $data = $tab === 'logins'
            ? $this->loginRows($viewer, $f)
            : $this->report->rows($viewer, $f)->map(fn ($r) => $r->toArray());

        return Inertia::render('Attendance/Index', [
            'tab' => $tab,
            'rows' => $this->paginate($data, $request),
            'filters' => [
                'from' => $f->from->toDateString(),
                'to' => $f->to->toDateString(),
                'room_id' => $f->roomId,
                'teacher_id' => $f->teacherId,
                'role' => $f->role?->value,
            ],
            'rooms' => $this->roomOptions($viewer)->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->values(),
            'teachers' => $this->teacherOptions($viewer)->map(fn ($u) => ['id' => $u->id, 'full_name' => $u->full_name])->values(),
            'roles' => collect($this->allowedRoles($viewer))->map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label()])->values(),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $f = $this->filters($request);

        return Excel::download(
            new AttendanceExport($this->report->rows($request->user(), $f)),
            "attendance-{$f->from->toDateString()}-{$f->to->toDateString()}.xlsx",
        );
    }

    public function exportLogins(Request $request): BinaryFileResponse
    {
        $f = $this->filters($request);

        return Excel::download(
            new LoginHistoryExport($this->loginRows($request->user(), $f)),
            "login-history-{$f->from->toDateString()}-{$f->to->toDateString()}.xlsx",
        );
    }

    private function filters(Request $request): AttendanceFilters
    {
        $viewer = $request->user();
        $tz = config('app.timezone');
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'room_id' => ['nullable', 'integer', Rule::in($this->roomOptions($viewer)->modelKeys())],
            'teacher_id' => ['nullable', 'integer', Rule::in($this->teacherOptions($viewer)->modelKeys())],
            'role' => ['nullable', Rule::in(array_map(fn (Role $r) => $r->value, $this->allowedRoles($viewer)))],
        ]);

        $today = CarbonImmutable::now($tz)->startOfDay();
        $from = $request->filled('from') ? CarbonImmutable::parse($request->query('from'), $tz)->startOfDay() : $today->startOfMonth();
        $to = $request->filled('to') ? CarbonImmutable::parse($request->query('to'), $tz)->startOfDay() : $today;

        if ($to < $from) {
            $to = $from;
        }
        abort_if($from->diffInDays($to) > 366, 422, 'Date range may not exceed 366 days.');

        return new AttendanceFilters(
            $from, $to,
            $request->filled('room_id') ? (int) $request->query('room_id') : null,
            $request->filled('teacher_id') ? (int) $request->query('teacher_id') : null,
            $request->filled('role') ? Role::from($request->query('role')) : null,
        );
    }

    /** @return Collection<int, Room> */
    private function roomOptions(User $viewer): Collection
    {
        $q = Room::query()->orderBy('name');
        if (! $viewer->isPrincipal()) {
            $ids = $this->hierarchy->assignableTeacherIds($viewer)->all();
            $q->whereHas('teachers', fn ($t) => $t->whereIn('users.id', $ids));
        }

        return $q->get();
    }

    /** @return Collection<int, User> */
    private function teacherOptions(User $viewer): Collection
    {
        return User::query()->whereIn('id', $this->hierarchy->assignableTeacherIds($viewer)->all())
            ->orderBy('first_name')->orderBy('last_name')->get();
    }

    /** @return list<Role> */
    private function allowedRoles(User $viewer): array
    {
        return match ($viewer->role) {
            Role::Principal => [Role::Principal, Role::HeadTeacher, Role::Teacher, Role::Student],
            Role::HeadTeacher => [Role::Teacher, Role::Student],
            default => [Role::Student],
        };
    }

    /** @return Collection<int, array<string, mixed>> */
    private function loginRows(User $viewer, AttendanceFilters $f): Collection
    {
        $tz = config('app.timezone');
        $users = User::query()->whereIn('id', $this->hierarchy->visibleUserIds($viewer)->all())
            ->when($f->role, fn ($q, $role) => $q->where('role', $role->value))
            ->get()
            // Same semantics as Hierarchy::canViewAttendanceOf, without a query per user.
            ->filter(fn (User $u) => $u->is($viewer) || match (true) {
                $viewer->isPrincipal() => true,
                $viewer->isHeadTeacher() => ! ($u->isPrincipal() || $u->isHeadTeacher()),
                default => ! $u->teaches() && ! $u->isPrincipal(),
            })->keyBy('id');

        return SiteSession::query()
            ->whereIn('user_id', $users->keys()->all())
            ->where('logged_in_at', '>=', $f->from->setTimezone($tz)->startOfDay())
            ->where('logged_in_at', '<=', $f->to->setTimezone($tz)->endOfDay())
            ->orderByDesc('logged_in_at')
            ->get()
            ->map(function (SiteSession $s) use ($users, $tz) {
                $u = $users[$s->user_id];
                $end = $s->logged_out_at ?? $s->last_seen_at;

                return [
                    'name' => $u->full_name,
                    'identifier' => $u->isStudent() ? $u->student_id : $u->email,
                    'role' => $u->role->label(),
                    'loggedIn' => $s->logged_in_at->setTimezone($tz)->format('Y-m-d H:i'),
                    'loggedOut' => $s->logged_out_at?->setTimezone($tz)->format('Y-m-d H:i'),
                    'endedBy' => $s->ended_by,
                    'minutes' => max(0, (int) floor($s->logged_in_at->diffInSeconds($end, false) / 60)),
                ];
            })->values();
    }

    private function paginate(Collection $items, Request $request): LengthAwarePaginator
    {
        $page = max(1, (int) $request->query('page', 1));

        return (new LengthAwarePaginator(
            $items->forPage($page, self::PER_PAGE)->values(),
            $items->count(), self::PER_PAGE, $page, ['path' => $request->url()],
        ))->withQueryString();
    }
}

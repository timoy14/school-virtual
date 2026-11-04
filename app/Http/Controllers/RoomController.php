<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Http\Requests\RoomRequest;
use App\Models\Room;
use App\Models\User;
use App\Services\Hierarchy;
use App\Services\RoomSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class RoomController extends Controller
{
    public function __construct(private Hierarchy $hierarchy) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $now = CarbonImmutable::now(config('app.timezone'));

        $query = Room::query()->with(['presences' => fn ($q) => $q->open()->where('observer', false)->with('user')])->orderBy('name');
        if (! $user->isPrincipal()) {
            $query->whereHas($user->teaches() ? 'teachers' : 'students', fn ($q) => $q->where('users.id', $user->id));
        }

        $rooms = $query->get()->map(function (Room $room) use ($user, $now) {
            $schedule = new RoomSchedule($room);
            $window = $schedule->currentWindow($now);

            return [
                'id' => $room->id,
                'name' => $room->name,
                'schedule_label' => $schedule->label(),
                'is_open' => $window !== null,
                'opens_at' => $window ? null : $schedule->nextOpening($now)?->toIso8601String(),
                'closes_at' => $window ? $window['end']->toIso8601String() : null,
                'can_enter' => $user->teaches() || $user->isPrincipal() || $window !== null,
                'can_edit' => $user->isPrincipal() || $room->owner_id === $user->id,
                'occupants' => $room->presences->unique('user_id')
                    ->map(fn ($p) => $p->user->full_name)->values()->all(),
            ];
        })->values();

        return Inertia::render('Rooms/Index', [
            'rooms' => $rooms,
            'canCreate' => $user->teaches() || $user->isPrincipal(),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->form($request, null);
    }

    public function store(RoomRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $owner = $request->resolveOwner();

        DB::transaction(function () use ($data, $owner) {
            $room = new Room;
            $this->fill($room, $data);
            $room->owner_id = $owner->id;
            $room->livekit_name = 'pending-'.Str::uuid();
            $room->save();
            $room->livekit_name = 'room-'.$room->id.'-'.Str::lower(Str::random(8));
            $room->save();
            $this->syncRoster($room, $data);
        });

        return redirect()->route('rooms.index')->with('status', 'Room created.');
    }

    public function edit(Request $request, Room $room): Response
    {
        $this->authorizeRoom($request, $room);

        return $this->form($request, $room);
    }

    public function update(RoomRequest $request, Room $room): RedirectResponse
    {
        $data = $request->validated();
        $owner = $request->resolveOwner();

        DB::transaction(function () use ($room, $data, $owner) {
            $this->fill($room, $data);
            // A reassigned previous owner stays on the roster only if picked as a co-teacher.
            $room->owner_id = $owner->id;
            $room->save();
            $this->syncRoster($room, $data);
        });

        return redirect()->route('rooms.index')->with('status', 'Room updated.');
    }

    public function destroy(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeRoom($request, $room);
        abort_if($room->hasAttendance(), 422, 'A room with attendance records cannot be deleted.');

        $room->delete();

        return redirect()->route('rooms.index')->with('status', 'Room deleted.');
    }

    private function authorizeRoom(Request $request, Room $room): void
    {
        $user = $request->user();
        abort_unless($user->isPrincipal() || $room->owner_id === $user->id, 403);
    }

    /** @param  array<string, mixed>  $data */
    private function fill(Room $room, array $data): void
    {
        $room->name = $data['name'];
        $room->weekdays = collect($data['weekdays'])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all();
        $room->start_time = $data['start_time'];
        $room->end_time = $data['end_time'];
        $room->starts_on = $data['starts_on'];
        $room->ends_on = $data['ends_on'];
    }

    /**
     * Owner is always a teacher; existing members keep their added_on date. Removal ends the
     * membership (removed_on = today) rather than deleting it; a re-add starts a new period.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncRoster(Room $room, array $data): void
    {
        $wanted = collect([$room->owner_id => 'teacher'])
            ->union(collect($data['co_teacher_ids'])->mapWithKeys(fn ($id) => [(int) $id => 'teacher']))
            ->union(collect($data['student_ids'])->mapWithKeys(fn ($id) => [(int) $id => 'student']));

        $today = now()->toDateString();
        $current = DB::table('room_user')->where('room_id', $room->id)->whereNull('removed_on');
        $existing = (clone $current)->get()->keyBy('user_id');

        foreach ($existing as $userId => $row) {
            if ($wanted->get($userId) !== $row->role) {
                DB::table('room_user')->where('id', $row->id)->update(['removed_on' => $today, 'updated_at' => now()]);
            }
        }

        foreach ($wanted as $userId => $role) {
            if ($existing->get($userId)?->role === $role) {
                continue;
            }
            DB::table('room_user')->insert([
                'room_id' => $room->id, 'user_id' => $userId, 'role' => $role,
                'added_on' => $today, 'removed_on' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function form(Request $request, ?Room $room): Response
    {
        $viewer = $request->user();
        $people = fn ($ids, Role ...$roles) => User::query()
            ->whereIn('id', $ids)
            ->whereIn('role', array_map(fn (Role $r) => $r->value, $roles))
            ->where('status', UserStatus::Active->value)
            ->orderBy('last_name')->orderBy('first_name')
            ->get()
            ->map(fn (User $u) => ['id' => $u->id, 'full_name' => $u->full_name]);

        $teachers = $people($this->hierarchy->assignableTeacherIds($viewer), Role::Teacher, Role::HeadTeacher);
        $students = $people($this->hierarchy->manageableStudentIds($viewer), Role::Student);

        if ($room) {
            $room->load(['teachers:id,first_name,last_name', 'students:id']);
        }

        return Inertia::render('Rooms/Form', [
            'room' => $room ? [
                'id' => $room->id,
                'name' => $room->name,
                'owner_id' => $room->owner_id,
                'weekdays' => $room->weekdays,
                'start_time' => substr($room->start_time, 0, 5),
                'end_time' => substr($room->end_time, 0, 5),
                'starts_on' => $room->starts_on->toDateString(),
                'ends_on' => $room->ends_on->toDateString(),
                'co_teacher_ids' => $room->teachers->pluck('id')->reject(fn ($id) => $id === $room->owner_id)->values(),
                'student_ids' => $room->students->pluck('id')->values(),
            ] : null,
            'teachers' => $teachers,
            'current_co_teachers' => $room ? $room->teachers
                ->reject(fn ($t) => $t->id === $room->owner_id)
                ->map(fn ($t) => ['id' => $t->id, 'full_name' => $t->full_name])->values() : [],
            'students' => $students,
            'owners' => $viewer->isPrincipal() ? $people(
                User::query()->whereIn('role', [Role::Teacher->value, Role::HeadTeacher->value])->pluck('id'),
                Role::Teacher, Role::HeadTeacher,
            )->when($room && $room->owner->status !== UserStatus::Active, fn ($c) => $c->prepend(
                ['id' => $room->owner->id, 'full_name' => $room->owner->full_name],
            ))->values() : [],
            'isPrincipal' => $viewer->isPrincipal(),
            'cancellations' => $room ? $room->cancellations()
                ->whereDate('date', '>=', now()->toDateString())->orderBy('date')->get()
                ->map(fn ($c) => $c->date->toDateString())->values() : [],
            'has_attendance' => $room?->hasAttendance() ?? false,
            'capacity' => Room::CAPACITY,
            'today' => now()->toDateString(),
        ]);
    }
}

<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class AttendanceReport
{
    public function __construct(private Hierarchy $hierarchy) {}

    /** @return Collection<int, AttendanceRow> */
    public function rows(User $viewer, AttendanceFilters $f): Collection
    {
        if ($viewer->isStudent()) {
            return collect();
        }

        $tz = config('app.timezone');
        $now = CarbonImmutable::now($tz);
        $rooms = $this->visibleRooms($viewer, $f);
        if ($rooms->isEmpty()) {
            return collect();
        }

        $from = $f->from->setTimezone($tz)->startOfDay();
        $to = $f->to->setTimezone($tz)->endOfDay();

        // One query for every presence in range; grouped in memory.
        $presences = RoomPresence::query()
            ->whereIn('room_id', $rooms->modelKeys())
            ->where('observer', false)
            ->where('joined_at', '>=', $from)
            ->where('joined_at', '<=', $to)
            ->with('user')
            ->get()
            ->groupBy(fn (RoomPresence $p) => $p->room_id.'|'.$p->joined_at->setTimezone($tz)->toDateString());

        $visibleIds = $this->hierarchy->visibleUserIds($viewer);
        $visible = $visibleIds->flip();
        $canSeeTeacher = [];
        $rows = collect();

        foreach ($rooms as $room) {
            $occurrences = (new RoomSchedule($room))->occurrencesBetween($f->from, $f->to)
                ->keyBy('date');
            $dates = $occurrences->keys()
                ->merge($presences->keys()->filter(fn ($k) => str_starts_with($k, $room->id.'|'))
                    ->map(fn ($k) => substr($k, strlen($room->id) + 1)))
                ->unique();

            foreach ($dates as $date) {
                $day = $presences->get($room->id.'|'.$date, collect());
                $occ = $occurrences->get($date);
                $byUser = $day->groupBy('user_id');

                if ($occ && $this->hasHappened($occ, $date, $now)) {
                    $scheduled = (int) floor($occ['start']->diffInSeconds($occ['end'], true) / 60);
                    $effectiveEnd = $occ['end']->min($now);

                    foreach ($room->studentsIncludingRemoved as $student) {
                        if (! isset($visible[$student->id]) || ! $this->onRosterOn($student, $date)) {
                            continue;
                        }
                        $mine = $byUser->get($student->id, collect());
                        if ($mine->isEmpty() && $this->deactivatedBy($student, $date, $tz)) {
                            continue;
                        }
                        $intervals = $mine->map(fn (RoomPresence $p) => $this->interval($p, $now))
                            ->map(fn ($i) => [$i[0]->max($occ['start']), $i[1]->min($effectiveEnd)])
                            ->filter(fn ($i) => $i[1] > $i[0])->all();

                        $rows->push(new AttendanceRow(
                            $student->id, $student->full_name, $student->student_id, Role::Student,
                            $room->id, $room->name, $date,
                            ...$this->firstLast($mine, $now, $tz), minutesPresent: (int) floor($this->union($intervals) / 60), minutesScheduled: $scheduled,
                        ));
                    }
                }

                // Teacher rows: anyone teaching with non-observer presences that day.
                foreach ($byUser as $userId => $mine) {
                    $user = $mine->first()->user;
                    if (! $user->role->teaches()) {
                        continue;
                    }
                    $canSeeTeacher[$userId] ??= $this->hierarchy->canViewAttendanceOf($viewer, $user, $visibleIds);
                    if (! $canSeeTeacher[$userId]) {
                        continue;
                    }
                    $intervals = $mine->map(fn (RoomPresence $p) => $this->interval($p, $now))->all();
                    $scheduled = $occ ? (int) floor($occ['start']->diffInSeconds($occ['end'], true) / 60) : null;

                    $rows->push(new AttendanceRow(
                        $user->id, $user->full_name, null, $user->role,
                        $room->id, $room->name, $date,
                        ...$this->firstLast($mine, $now, $tz), minutesPresent: (int) floor($this->union($intervals) / 60), minutesScheduled: $scheduled,
                    ));
                }
            }
        }

        return $rows
            ->when($f->role, fn ($c, $role) => $c->filter(fn (AttendanceRow $r) => $r->role === $role))
            ->sort(fn (AttendanceRow $a, AttendanceRow $b) => strcmp($b->date, $a->date)
                ?: strcmp($a->roomName, $b->roomName) ?: strcmp($a->name, $b->name))
            ->values();
    }

    /** @return Collection<int, Room> */
    private function visibleRooms(User $viewer, AttendanceFilters $f): Collection
    {
        $q = Room::query()->with(['studentsIncludingRemoved', 'cancellations:id,room_id,date']);

        if (! $viewer->isPrincipal()) {
            $ids = $this->hierarchy->assignableTeacherIds($viewer);
            $q->whereHas('teachers', fn ($t) => $t->whereIn('users.id', $ids->all()));
        }
        if ($f->roomId) {
            $q->whereKey($f->roomId);
        }
        if ($f->teacherId) {
            $q->whereHas('teachers', fn ($t) => $t->where('users.id', $f->teacherId));
        }

        return $q->get();
    }

    /** Membership periods are half-open: [added_on, removed_on). */
    private function onRosterOn(User $student, string $date): bool
    {
        $removed = $student->pivot->removed_on;

        return $student->pivot->added_on <= $date && ($removed === null || $date < $removed);
    }

    /** Deactivated on or before $date: no more absent rows (days they did attend are kept). */
    private function deactivatedBy(User $student, string $date, string $tz): bool
    {
        return $student->deactivated_at !== null
            && $student->deactivated_at->setTimezone($tz)->toDateString() <= $date;
    }

    /** @param array{start: CarbonImmutable, end: CarbonImmutable} $occ */
    private function hasHappened(array $occ, string $date, CarbonImmutable $now): bool
    {
        return $date < $now->toDateString()
            || ($date === $now->toDateString() && $occ['start'] <= $now);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function interval(RoomPresence $p, CarbonImmutable $now): array
    {
        $start = CarbonImmutable::instance($p->joined_at);
        // A never-closed presence is capped at the end of the day it started.
        $end = $p->left_at
            ? CarbonImmutable::instance($p->left_at)
            : $now->min($start->setTimezone(config('app.timezone'))->endOfDay());

        return [$start, $end->max($start)];
    }

    /** @return array{firstJoined: ?string, lastLeft: ?string} */
    private function firstLast(Collection $presences, CarbonImmutable $now, string $tz): array
    {
        if ($presences->isEmpty()) {
            return ['firstJoined' => null, 'lastLeft' => null];
        }
        $intervals = $presences->map(fn (RoomPresence $p) => $this->interval($p, $now));

        return [
            'firstJoined' => CarbonImmutable::createFromTimestamp($intervals->min(fn ($i) => $i[0]->getTimestamp()), $tz)->format('H:i'),
            'lastLeft' => CarbonImmutable::createFromTimestamp($intervals->max(fn ($i) => $i[1]->getTimestamp()), $tz)->format('H:i'),
        ];
    }

    /** @param array<int, array{CarbonImmutable, CarbonImmutable}> $intervals */
    private function union(array $intervals): int
    {
        usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);
        $total = 0;
        $curStart = $curEnd = null;

        foreach ($intervals as [$s, $e]) {
            $s = $s->getTimestamp();
            $e = $e->getTimestamp();
            if ($curEnd === null || $s > $curEnd) {
                $total += $curEnd === null ? 0 : $curEnd - $curStart;
                [$curStart, $curEnd] = [$s, $e];
            } else {
                $curEnd = max($curEnd, $e);
            }
        }

        return $total + ($curEnd === null ? 0 : $curEnd - $curStart);
    }
}

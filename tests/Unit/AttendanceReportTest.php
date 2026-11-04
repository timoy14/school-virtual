<?php

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Room;
use App\Models\RoomCancellation;
use App\Models\RoomPresence;
use App\Models\User;
use App\Services\AttendanceFilters;
use App\Services\AttendanceReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-11-06 12:00:00'); // Friday, after the 08:00-09:00 window
    $this->ht = User::factory()->headTeacher()->create();
    $this->T1 = User::factory()->teacher()->create(['head_teacher_id' => $this->ht->id]);
    $this->T2 = User::factory()->teacher()->create();
    $this->S1 = User::factory()->student()->create();
    $this->S2 = User::factory()->student()->create();
    $this->S1->teachers()->attach($this->T1);
    $this->S2->teachers()->attach($this->T2);
    $this->principal = User::factory()->principal()->create();

    $this->room = Room::forceCreate([
        'name' => 'Math', 'owner_id' => $this->T1->id, 'weekdays' => [1, 3, 5],
        'start_time' => '08:00:00', 'end_time' => '09:00:00',
        'starts_on' => '2026-11-02', 'ends_on' => '2026-11-30', 'livekit_name' => 'room-a',
    ]);
    $this->room->teachers()->attach($this->T1->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);
    $this->room->students()->attach($this->S1->id, ['role' => 'student', 'added_on' => '2026-11-01']);
    $this->room->students()->attach($this->S2->id, ['role' => 'student', 'added_on' => '2026-11-01']);

    $this->presence = fn (User $u, string $in, ?string $out, bool $observer = false) => RoomPresence::create([
        'room_id' => $this->room->id, 'user_id' => $u->id, 'livekit_identity' => 'id-'.uniqid(),
        'joined_at' => CarbonImmutable::parse($in, config('app.timezone')),
        'left_at' => $out ? CarbonImmutable::parse($out, config('app.timezone')) : null,
        'observer' => $observer,
    ]);
    $this->filters = fn (array $o = []) => new AttendanceFilters(...[
        'from' => CarbonImmutable::parse('2026-11-02', config('app.timezone')),
        'to' => CarbonImmutable::parse('2026-11-06', config('app.timezone')),
        ...$o,
    ]);
    $this->rows = fn (User $v, array $o = []) => app(AttendanceReport::class)->rows($v, ($this->filters)($o));
    $this->find = fn ($rows, User $u, string $date) => $rows->first(fn ($r) => $r->userId === $u->id && $r->date === $date);
});

it('gives a student who never joined 0 of 60', function () {
    $r = ($this->find)(($this->rows)($this->principal), $this->S1, '2026-11-04');

    expect($r->minutesPresent)->toBe(0)->and($r->minutesScheduled)->toBe(60)
        ->and($r->firstJoined)->toBeNull()->and($r->lastLeft)->toBeNull();
});

it('clips to the window and merges overlapping presences', function () {
    ($this->presence)($this->S1, '2026-11-04 07:50', '2026-11-04 08:20');
    ($this->presence)($this->S1, '2026-11-04 08:15', '2026-11-04 08:40');

    $r = ($this->find)(($this->rows)($this->principal), $this->S1, '2026-11-04');

    expect($r->minutesPresent)->toBe(40)->and($r->firstJoined)->toBe('07:50')->and($r->lastLeft)->toBe('08:40');
});

it('caps a long presence at the scheduled length', function () {
    ($this->presence)($this->S1, '2026-11-04 08:00', '2026-11-04 09:30');

    expect(($this->find)(($this->rows)($this->principal), $this->S1, '2026-11-04')->minutesPresent)->toBe(60);
});

it('has no rows for a cancelled day', function () {
    RoomCancellation::create(['room_id' => $this->room->id, 'date' => '2026-11-04']);

    expect(($this->rows)($this->principal)->where('date', '2026-11-04'))->toBeEmpty();
});

it('omits days before a student was added', function () {
    $this->room->students()->updateExistingPivot($this->S1->id, ['added_on' => '2026-11-06']);
    $rows = ($this->rows)($this->principal)->where('userId', $this->S1->id);

    expect($rows->pluck('date')->all())->toBe(['2026-11-06']);
});

it('excludes future occurrences and not-yet-started ones today', function () {
    $this->travelTo('2026-11-04 07:00:00');
    expect(($this->rows)($this->principal)->pluck('date')->unique()->values()->all())->toBe(['2026-11-02']);

    $this->travelTo('2026-11-04 08:30:00');
    ($this->presence)($this->S1, '2026-11-04 08:00', null);
    $r = ($this->find)(($this->rows)($this->principal), $this->S1, '2026-11-04');
    expect($r->minutesPresent)->toBe(30)->and($r->minutesScheduled)->toBe(60);
});

it('hides other teachers students from a teacher', function () {
    $rows = ($this->rows)($this->T1);

    expect($rows->where('userId', $this->S2->id))->toBeEmpty()
        ->and($rows->where('userId', $this->S1->id))->not->toBeEmpty();
});

it('shows a head teacher the teacher rows of teachers under them', function () {
    ($this->presence)($this->T1, '2026-11-04 07:55', '2026-11-04 09:05');
    ($this->presence)($this->principal, '2026-11-04 08:00', '2026-11-04 09:00', true);

    $r = ($this->find)(($this->rows)($this->ht), $this->T1, '2026-11-04');

    expect($r->role)->toBe(Role::Teacher)->and($r->minutesPresent)->toBe(70)
        ->and($r->minutesScheduled)->toBe(60)->and($r->studentId)->toBeNull();
});

it('does not show teachers to other teachers or observers to anyone', function () {
    $this->room->teachers()->attach($this->T2->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);
    ($this->presence)($this->T2, '2026-11-04 08:00', '2026-11-04 09:00');
    ($this->presence)($this->principal, '2026-11-04 08:00', '2026-11-04 09:00', true);

    expect(($this->rows)($this->T1)->where('role', Role::Teacher)->where('userId', $this->T2->id))->toBeEmpty()
        ->and(($this->rows)($this->principal)->where('userId', $this->principal->id))->toBeEmpty();
});

it('reports teacher presence on non-scheduled days with null scheduled', function () {
    ($this->presence)($this->T1, '2026-11-03 10:00', '2026-11-03 10:30');

    $r = ($this->find)(($this->rows)($this->principal), $this->T1, '2026-11-03');

    expect($r->minutesPresent)->toBe(30)->and($r->minutesScheduled)->toBeNull();
});

it('filters by role, room and teacher', function () {
    ($this->presence)($this->T1, '2026-11-04 08:00', '2026-11-04 09:00');

    $teachers = ($this->rows)($this->principal, ['role' => Role::Teacher]);
    expect($teachers)->not->toBeEmpty()->and($teachers->every(fn ($r) => $r->role === Role::Teacher))->toBeTrue()
        ->and(($this->rows)($this->principal, ['roomId' => 9999]))->toBeEmpty()
        ->and(($this->rows)($this->principal, ['teacherId' => $this->T2->id]))->toBeEmpty()
        ->and(($this->rows)($this->principal, ['teacherId' => $this->T1->id]))->not->toBeEmpty();
});

it('sorts by date desc, room, name', function () {
    $dates = ($this->rows)($this->principal)->pluck('date')->all();

    expect($dates)->toBe(collect($dates)->sortDesc()->values()->all());
});

it('caps a never-closed presence at the end of its day', function () {
    ($this->presence)($this->T1, '2026-11-02 08:00', null);
    $r = ($this->find)(($this->rows)($this->principal), $this->T1, '2026-11-02');

    expect($r->minutesPresent)->toBeLessThanOrEqual(16 * 60)->and($r->minutesPresent)->toBeGreaterThan(0)
        ->and($r->lastLeft)->toBe('23:59');
});

it('counts an open presence today up to now', function () {
    ($this->presence)($this->T1, '2026-11-06 08:00', null);
    $r = ($this->find)(($this->rows)($this->principal), $this->T1, '2026-11-06');

    expect($r->minutesPresent)->toBe(240)->and($r->lastLeft)->toBe('12:00');
});

describe('visibility with two head teachers sharing a room', function () {
    beforeEach(function () {
        $this->htB = User::factory()->headTeacher()->create();
        $this->T2->update(['head_teacher_id' => $this->htB->id]);
        $this->room->teachers()->attach($this->T2->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);
        ($this->presence)($this->T1, '2026-11-04 08:00', '2026-11-04 09:00');
        ($this->presence)($this->T2, '2026-11-04 08:00', '2026-11-04 09:00');
        ($this->presence)($this->htB, '2026-11-04 08:00', '2026-11-04 09:00');
    });

    it('shows head teacher A only their own teachers and students', function () {
        $ids = ($this->rows)($this->ht)->pluck('userId')->unique();

        expect($ids->contains($this->T1->id))->toBeTrue()
            ->and($ids->contains($this->S1->id))->toBeTrue()
            ->and($ids->contains($this->T2->id))->toBeFalse()
            ->and($ids->contains($this->htB->id))->toBeFalse()
            ->and($ids->contains($this->S2->id))->toBeFalse();
    });

    it('shows teacher T1 own students but not T2 students in a shared room', function () {
        $ids = ($this->rows)($this->T1)->pluck('userId')->unique();

        expect($ids->contains($this->S1->id))->toBeTrue()
            ->and($ids->contains($this->S2->id))->toBeFalse()
            ->and($ids->contains($this->T2->id))->toBeFalse();
    });

    it('scopes head teacher rooms to rooms with their teachers', function () {
        $other = Room::forceCreate([
            'name' => 'Science', 'owner_id' => $this->T2->id, 'weekdays' => [1, 3, 5],
            'start_time' => '08:00:00', 'end_time' => '09:00:00',
            'starts_on' => '2026-11-02', 'ends_on' => '2026-11-30', 'livekit_name' => 'room-b',
        ]);
        $other->teachers()->attach($this->T2->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);
        $other->students()->attach($this->S2->id, ['role' => 'student', 'added_on' => '2026-11-01']);

        expect(($this->rows)($this->ht)->where('roomId', $other->id))->toBeEmpty()
            ->and(($this->rows)($this->htB)->where('roomId', $other->id))->not->toBeEmpty();
    });
});

it('does not double count overlapping presences from two sessions (sids) of one student', function () {
    RoomPresence::create(['room_id' => $this->room->id, 'user_id' => $this->S1->id, 'livekit_identity' => "u{$this->S1->id}",
        'livekit_sid' => 'PA_tab1', 'joined_at' => CarbonImmutable::parse('2026-11-04 08:00', config('app.timezone')),
        'left_at' => CarbonImmutable::parse('2026-11-04 08:30', config('app.timezone'))]);
    RoomPresence::create(['room_id' => $this->room->id, 'user_id' => $this->S1->id, 'livekit_identity' => "u{$this->S1->id}",
        'livekit_sid' => 'PA_tab2', 'joined_at' => CarbonImmutable::parse('2026-11-04 08:10', config('app.timezone')),
        'left_at' => CarbonImmutable::parse('2026-11-04 08:40', config('app.timezone'))]);

    expect(($this->find)(($this->rows)($this->principal), $this->S1, '2026-11-04')->minutesPresent)->toBe(40);
});

it('keeps a removed student\'s past rows and drops dates from the removal on', function () {
    ($this->presence)($this->S1, '2026-11-02 08:00', '2026-11-02 08:30');
    $this->room->studentsIncludingRemoved()->updateExistingPivot($this->S1->id, ['removed_on' => '2026-11-06']);

    $rows = ($this->rows)($this->principal)->where('userId', $this->S1->id);

    expect($rows->pluck('date')->sort()->values()->all())->toBe(['2026-11-02', '2026-11-04'])
        ->and(($this->find)($rows, $this->S1, '2026-11-02')->minutesPresent)->toBe(30);
});

it('reports each roster membership period of a re-added student once', function () {
    $this->room->studentsIncludingRemoved()->updateExistingPivot($this->S1->id, ['removed_on' => '2026-11-04']);
    $this->room->studentsIncludingRemoved()->attach($this->S1->id, ['role' => 'student', 'added_on' => '2026-11-06']);

    $rows = ($this->rows)($this->principal)->where('userId', $this->S1->id);

    expect($rows->pluck('date')->sort()->values()->all())->toBe(['2026-11-02', '2026-11-06']);
});

it('stops absent rows for a student from the day they were deactivated, keeping attended ones', function () {
    ($this->presence)($this->S1, '2026-11-04 08:00', '2026-11-04 08:20');
    $this->S2->forceFill(['status' => UserStatus::Deactivated, 'deactivated_at' => '2026-11-04 07:00:00'])->save();
    $this->S1->forceFill(['status' => UserStatus::Deactivated, 'deactivated_at' => '2026-11-04 10:00:00'])->save();

    $rows = ($this->rows)($this->principal);

    expect($rows->where('userId', $this->S2->id)->pluck('date')->values()->all())->toBe(['2026-11-02'])
        ->and($rows->where('userId', $this->S1->id)->pluck('date')->sort()->values()->all())->toBe(['2026-11-02', '2026-11-04'])
        ->and(($this->find)($rows, $this->S1, '2026-11-04')->minutesPresent)->toBe(20);
});

<?php

use App\Enums\UserStatus;
use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function roomPayload(array $over = []): array
{
    return array_merge([
        'name' => 'Math 7',
        'weekdays' => [3, 1, 3],
        'start_time' => '09:00',
        'end_time' => '10:00',
        'starts_on' => '2026-11-02',
        'ends_on' => '2027-03-31',
        'co_teacher_ids' => [],
        'student_ids' => [],
    ], $over);
}

function studentsOf(User $teacher, int $n): array
{
    return User::factory()->student()->count($n)->create()
        ->each(fn ($s) => $s->teachers()->attach($teacher))->pluck('id')->all();
}

it('lets a teacher create a room with 10 own students', function () {
    $t = User::factory()->teacher()->create();
    $ids = studentsOf($t, 10);

    $this->actingAs($t)->post('/rooms', roomPayload(['student_ids' => $ids]))->assertRedirect('/rooms');

    $room = Room::firstOrFail();
    expect($room->owner_id)->toBe($t->id)
        ->and($room->weekdays)->toBe([1, 3])
        ->and($room->livekit_name)->toMatch('/^room-'.$room->id.'-[a-z0-9]{8}$/')
        ->and($room->teachers->pluck('id')->all())->toBe([$t->id])
        ->and($room->students)->toHaveCount(10);
});

it('rejects an 11th student with the capacity message', function () {
    $t = User::factory()->teacher()->create();
    $ids = studentsOf($t, 11);

    $this->actingAs($t)->postJson('/rooms', roomPayload(['student_ids' => $ids]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['student_ids' => 'A room can hold at most 11 people including teachers.']);
    expect(Room::count())->toBe(0);
});

it('rejects a student of another teacher', function () {
    $t = User::factory()->teacher()->create();
    $other = User::factory()->teacher()->create();
    $foreign = studentsOf($other, 1);

    $this->actingAs($t)->postJson('/rooms', roomPayload(['student_ids' => $foreign]))->assertStatus(422);
});

it('rejects inactive students and invalid schedules', function () {
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->deactivated()->create();
    $s->teachers()->attach($t);

    $this->actingAs($t)->postJson('/rooms', roomPayload(['student_ids' => [$s->id]]))->assertStatus(422);
    $this->actingAs($t)->postJson('/rooms', roomPayload(['end_time' => '08:00']))->assertJsonValidationErrors('end_time');
    $this->actingAs($t)->postJson('/rooms', roomPayload(['ends_on' => '2026-01-01']))->assertJsonValidationErrors('ends_on');
    $this->actingAs($t)->postJson('/rooms', roomPayload(['weekdays' => []]))->assertJsonValidationErrors('weekdays');
    $this->actingAs($t)->postJson('/rooms', roomPayload(['weekdays' => [8]]))->assertJsonValidationErrors('weekdays.0');
});

it('counts co-teachers toward capacity', function () {
    $h = User::factory()->headTeacher()->create();
    $c = User::factory()->teacher()->create(['head_teacher_id' => $h->id]);
    $ids = studentsOf($h, 10);

    $this->actingAs($h)->postJson('/rooms', roomPayload(['co_teacher_ids' => [$c->id], 'student_ids' => $ids]))
        ->assertStatus(422)->assertJsonValidationErrors('student_ids');
    $this->actingAs($h)->postJson('/rooms', roomPayload(['co_teacher_ids' => [$c->id], 'student_ids' => array_slice($ids, 0, 9)]))
        ->assertRedirect('/rooms');
});

it('forbids a non-owner teacher from editing, allows owner and principal', function () {
    $t = User::factory()->teacher()->create();
    $other = User::factory()->teacher()->create();
    $p = User::factory()->principal()->create();
    $this->actingAs($t)->post('/rooms', roomPayload());
    $room = Room::firstOrFail();

    $this->actingAs($other)->get("/rooms/{$room->id}/edit")->assertForbidden();
    $this->actingAs($other)->put("/rooms/{$room->id}", roomPayload())->assertForbidden();
    $this->actingAs($t)->get("/rooms/{$room->id}/edit")->assertOk();
    $this->actingAs($p)->put("/rooms/{$room->id}", roomPayload(['name' => 'Renamed']))->assertRedirect('/rooms');
    expect($room->fresh()->name)->toBe('Renamed')->and($room->fresh()->livekit_name)->toBe($room->livekit_name);
});

it('stores today as added_on for students added later and keeps earlier dates', function () {
    $t = User::factory()->teacher()->create();
    [$a, $b] = studentsOf($t, 2);
    $this->actingAs($t)->post('/rooms', roomPayload(['student_ids' => [$a]]));
    $room = Room::firstOrFail();
    $this->travelTo(now()->addDays(5));

    $this->actingAs($t)->put("/rooms/{$room->id}", roomPayload(['student_ids' => [$a, $b]]))->assertRedirect('/rooms');

    $students = $room->fresh()->students->keyBy('id');
    expect($students[$b]->pivot->added_on)->toBe(now()->toDateString())
        ->and($students[$a]->pivot->added_on)->not->toBe(now()->toDateString());
});

it('requires the principal to pick an active teaching owner', function () {
    $p = User::factory()->principal()->create();
    $t = User::factory()->teacher()->create();
    $s = studentsOf($t, 1);

    $this->actingAs($p)->postJson('/rooms', roomPayload())->assertJsonValidationErrors('owner_id');
    $this->actingAs($p)->postJson('/rooms', roomPayload(['owner_id' => $p->id]))->assertJsonValidationErrors('owner_id');
    $this->actingAs($p)->post('/rooms', roomPayload(['owner_id' => $t->id, 'student_ids' => $s]))->assertRedirect('/rooms');

    $room = Room::firstOrFail();
    expect($room->owner_id)->toBe($t->id)->and($room->teachers->pluck('id')->all())->toBe([$t->id]);
});

it('rejects principal students not linked to the owner or co-teachers', function () {
    $p = User::factory()->principal()->create();
    $t = User::factory()->teacher()->create();
    $other = User::factory()->teacher()->create();
    $foreign = studentsOf($other, 1);

    $this->actingAs($p)->postJson('/rooms', roomPayload(['owner_id' => $t->id, 'student_ids' => $foreign]))->assertStatus(422);
    $this->actingAs($p)->post('/rooms', roomPayload(['owner_id' => $t->id, 'co_teacher_ids' => [$other->id], 'student_ids' => $foreign]))->assertRedirect('/rooms');
});

it('lets only the owner or principal delete', function () {
    $t = User::factory()->teacher()->create();
    $other = User::factory()->teacher()->create();
    $p = User::factory()->principal()->create();
    $this->actingAs($t)->post('/rooms', roomPayload());
    $this->actingAs($t)->post('/rooms', roomPayload());
    [$r1, $r2] = Room::all();

    $this->actingAs($other)->delete("/rooms/{$r1->id}")->assertForbidden();
    $this->actingAs($t)->delete("/rooms/{$r1->id}")->assertRedirect('/rooms');
    $this->actingAs($p)->delete("/rooms/{$r2->id}")->assertRedirect('/rooms');
    expect(Room::count())->toBe(0);
});

it('does not let students create rooms', function () {
    $s = User::factory()->student()->create();
    $this->actingAs($s)->post('/rooms', roomPayload())->assertForbidden();
});

it('lets the owner edit a principal-created room and remove its co-teacher', function () {
    $p = User::factory()->principal()->create();
    $owner = User::factory()->teacher()->create();
    $co = User::factory()->teacher()->create();
    $this->actingAs($p)->post('/rooms', roomPayload(['owner_id' => $owner->id, 'co_teacher_ids' => [$co->id]]))->assertRedirect('/rooms');
    $room = Room::firstOrFail();

    $this->actingAs($owner)->put("/rooms/{$room->id}", roomPayload(['name' => 'Kept', 'co_teacher_ids' => [$co->id]]))->assertRedirect('/rooms');
    expect($room->fresh()->teachers->pluck('id')->sort()->values()->all())->toBe(collect([$owner->id, $co->id])->sort()->values()->all());

    $co->forceFill(['status' => UserStatus::Deactivated])->save();
    $this->actingAs($owner)->put("/rooms/{$room->id}", roomPayload(['co_teacher_ids' => [$co->id]]))->assertRedirect('/rooms');
    $this->actingAs($owner)->put("/rooms/{$room->id}", roomPayload(['co_teacher_ids' => []]))->assertRedirect('/rooms');
    expect($room->fresh()->teachers->pluck('id')->all())->toBe([$owner->id]);
});

it('enforces the cap on update', function () {
    $t = User::factory()->teacher()->create();
    $this->actingAs($t)->post('/rooms', roomPayload());
    $room = Room::firstOrFail();
    $ids = studentsOf($t, 11);

    $this->actingAs($t)->putJson("/rooms/{$room->id}", roomPayload(['student_ids' => $ids]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['student_ids' => 'A room can hold at most 11 people including teachers.']);
});

it('keeps a rostered student who left the owner scope when editing within the cap', function () {
    $t = User::factory()->teacher()->create();
    [$a, $b] = studentsOf($t, 2);
    $this->actingAs($t)->post('/rooms', roomPayload(['student_ids' => [$a, $b]]));
    $room = Room::firstOrFail();
    $t->students()->detach($a);

    $this->actingAs($t)->put("/rooms/{$room->id}", roomPayload(['student_ids' => [$a, $b]]))->assertRedirect('/rooms');
    expect($room->fresh()->students)->toHaveCount(2);
});

it('returns 422 rather than 500 for non-array rosters', function () {
    $t = User::factory()->teacher()->create();
    $this->actingAs($t)->postJson('/rooms', roomPayload(['co_teacher_ids' => 'x', 'student_ids' => 'y']))->assertStatus(422);
});

function attendedRoom(User $t): Room
{
    test()->actingAs($t)->post('/rooms', roomPayload());
    $room = Room::firstOrFail();
    RoomPresence::create(['room_id' => $room->id, 'user_id' => $t->id, 'livekit_identity' => "u{$t->id}",
        'joined_at' => '2026-11-04 09:05:00', 'left_at' => '2026-11-04 09:55:00']);

    return $room;
}

it('locks the schedule of a room that has attendance', function (string $field, mixed $value) {
    $t = User::factory()->teacher()->create();
    $room = attendedRoom($t);

    $this->actingAs($t)->putJson("/rooms/{$room->id}", roomPayload([$field => $value]))
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field => 'This room already has attendance. End it and create a new room to change its schedule.']);
    expect($room->fresh()->{$field === 'weekdays' ? 'weekdays' : $field})->toEqual($room->{$field});
})->with([
    ['start_time', '09:30'],
    ['end_time', '10:30'],
    ['weekdays', [1, 3, 5]],
    ['starts_on', '2026-11-03'],
]);

it('still allows name, roster and a later end date on a room with attendance', function () {
    $t = User::factory()->teacher()->create();
    [$s] = studentsOf($t, 1);
    $room = attendedRoom($t);

    $this->actingAs($t)->putJson("/rooms/{$room->id}", roomPayload([
        'name' => 'Math 7B', 'weekdays' => [1, 3], 'ends_on' => '2026-12-18', 'student_ids' => [$s],
    ]))->assertRedirect('/rooms');

    $room->refresh();
    expect($room->name)->toBe('Math 7B')->and($room->ends_on->toDateString())->toBe('2026-12-18')
        ->and($room->students->pluck('id')->all())->toBe([$s]);
});

it('rejects an end date before the last attended day', function () {
    $t = User::factory()->teacher()->create();
    $room = attendedRoom($t);

    $this->actingAs($t)->putJson("/rooms/{$room->id}", roomPayload(['ends_on' => '2026-11-03']))
        ->assertJsonValidationErrors('ends_on');
    $this->actingAs($t)->putJson("/rooms/{$room->id}", roomPayload(['ends_on' => '2026-11-04']))->assertRedirect('/rooms');
});

it('tells the form whether the room has attendance', function () {
    $t = User::factory()->teacher()->create();
    $this->actingAs($t)->post('/rooms', roomPayload());
    $room = Room::firstOrFail();
    $this->actingAs($t)->get("/rooms/{$room->id}/edit")
        ->assertInertia(fn ($a) => $a->where('has_attendance', false));

    RoomPresence::create(['room_id' => $room->id, 'user_id' => $t->id, 'livekit_identity' => "u{$t->id}", 'joined_at' => now()]);
    $this->actingAs($t)->get("/rooms/{$room->id}/edit")
        ->assertInertia(fn ($a) => $a->where('has_attendance', true));
});

it('soft-removes a student from the roster and re-adds them as a new membership', function () {
    $this->travelTo('2026-11-02 07:00:00');
    $t = User::factory()->teacher()->create();
    [$a, $b] = studentsOf($t, 2);
    $this->actingAs($t)->post('/rooms', roomPayload(['student_ids' => [$a, $b]]));
    $room = Room::firstOrFail();

    $this->travelTo('2026-11-09 07:00:00');
    $this->actingAs($t)->put("/rooms/{$room->id}", roomPayload(['student_ids' => [$b]]))->assertRedirect('/rooms');

    $room->refresh();
    expect($room->students->pluck('id')->all())->toBe([$b])
        ->and($room->studentsIncludingRemoved->firstWhere('id', $a)->pivot->removed_on)->toBe('2026-11-09');

    $this->travelTo('2026-11-16 07:00:00');
    $this->actingAs($t)->put("/rooms/{$room->id}", roomPayload(['student_ids' => [$a, $b]]))->assertRedirect('/rooms');

    $periods = $room->fresh()->studentsIncludingRemoved->where('id', $a)
        ->map(fn ($s) => [$s->pivot->added_on, $s->pivot->removed_on])->sortBy(0)->values()->all();
    expect($periods)->toBe([['2026-11-02', '2026-11-09'], ['2026-11-16', null]])
        ->and($room->fresh()->students->pluck('id')->sort()->values()->all())->toBe([$a, $b]);
});

it('does not count deactivated rostered students toward capacity', function () {
    $t = User::factory()->teacher()->create();
    $ids = studentsOf($t, 10);
    $this->actingAs($t)->post('/rooms', roomPayload(['student_ids' => $ids]));
    $room = Room::firstOrFail();
    User::find($ids[0])->forceFill(['status' => UserStatus::Deactivated])->save();
    [$new] = studentsOf($t, 1);

    $this->actingAs($t)->putJson("/rooms/{$room->id}", roomPayload(['student_ids' => [...$ids, $new]]))->assertRedirect('/rooms');
    expect($room->fresh()->students)->toHaveCount(11);
});

it('lets the principal change the owner; the old owner stays only if picked as co-teacher', function () {
    $p = User::factory()->principal()->create();
    [$old, $new, $other] = User::factory()->teacher()->count(3)->create();
    $this->actingAs($old)->post('/rooms', roomPayload());
    $room = Room::firstOrFail();

    $this->actingAs($p)->put("/rooms/{$room->id}", roomPayload(['owner_id' => $new->id, 'co_teacher_ids' => [$old->id]]))
        ->assertRedirect('/rooms');
    $room->refresh();
    expect($room->owner_id)->toBe($new->id)
        ->and($room->teachers->pluck('id')->sort()->values()->all())->toBe([$old->id, $new->id]);

    $this->actingAs($p)->put("/rooms/{$room->id}", roomPayload(['owner_id' => $other->id]))->assertRedirect('/rooms');
    expect($room->fresh()->teachers->pluck('id')->all())->toBe([$other->id]);
});

it('rejects an inactive or non-teaching new owner, and ignores owner_id from a teacher', function () {
    $p = User::factory()->principal()->create();
    $t = User::factory()->teacher()->create();
    $gone = User::factory()->teacher()->deactivated()->create();
    $s = User::factory()->student()->create();
    $this->actingAs($t)->post('/rooms', roomPayload());
    $room = Room::firstOrFail();

    $this->actingAs($p)->putJson("/rooms/{$room->id}", roomPayload(['owner_id' => $gone->id]))->assertJsonValidationErrors('owner_id');
    $this->actingAs($p)->putJson("/rooms/{$room->id}", roomPayload(['owner_id' => $s->id]))->assertJsonValidationErrors('owner_id');

    $other = User::factory()->teacher()->create();
    $this->actingAs($t)->put("/rooms/{$room->id}", roomPayload(['owner_id' => $other->id]));
    expect($room->fresh()->owner_id)->toBe($t->id);
});

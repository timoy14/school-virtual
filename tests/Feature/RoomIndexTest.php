<?php

use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function wedRoom(User $owner, array $students = [], array $over = []): Room
{
    $room = new Room(array_merge([
        'name' => 'Math 7', 'weekdays' => [3], 'start_time' => '08:00', 'end_time' => '09:00',
        'starts_on' => '2026-11-01', 'ends_on' => '2027-03-31',
    ], $over));
    $room->owner_id = $owner->id;
    $room->livekit_name = 'room-'.uniqid();
    $room->save();
    $room->teachers()->attach($owner->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);
    foreach ($students as $s) {
        $room->students()->attach($s->id, ['role' => 'student', 'added_on' => '2026-11-01']);
    }

    return $room;
}

it('redirects the dashboard to the room list', function () {
    $this->actingAs(User::factory()->student()->create())->get('/dashboard')->assertRedirect('/rooms');
});

it('shows a student only rostered rooms, open on Wednesday 08:30', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $mine = wedRoom($t, [$s]);
    wedRoom($t, [], ['name' => 'Other']);

    $this->actingAs($s)->get('/rooms')->assertInertia(fn (Assert $p) => $p
        ->component('Rooms/Index')
        ->has('rooms', 1)
        ->where('rooms.0.id', $mine->id)
        ->where('rooms.0.is_open', true)
        ->where('rooms.0.can_enter', true)
        ->where('rooms.0.can_edit', false)
        ->where('rooms.0.opens_at', null)
        ->where('rooms.0.closes_at', fn ($v) => str_starts_with($v, '2026-11-04T09:00:00')));
});

it('locks a student out on Tuesday with next Wednesday opening', function () {
    $this->travelTo('2026-11-10 12:00:00');
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    wedRoom($t, [$s]);

    $this->actingAs($s)->get('/rooms')->assertInertia(fn (Assert $p) => $p
        ->where('rooms.0.is_open', false)
        ->where('rooms.0.can_enter', false)
        ->where('rooms.0.closes_at', null)
        ->where('rooms.0.opens_at', fn ($v) => str_starts_with($v, '2026-11-11T08:00:00')));
});

it('lets teachers and principal enter when closed and sets can_edit', function () {
    $this->travelTo('2026-11-10 12:00:00');
    $t = User::factory()->teacher()->create();
    $co = User::factory()->teacher()->create();
    $p = User::factory()->principal()->create();
    $room = wedRoom($t);
    $room->teachers()->attach($co->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);

    $this->actingAs($t)->get('/rooms')->assertInertia(fn (Assert $a) => $a
        ->where('rooms.0.can_enter', true)->where('rooms.0.can_edit', true));
    $this->actingAs($co)->get('/rooms')->assertInertia(fn (Assert $a) => $a
        ->where('rooms.0.can_enter', true)->where('rooms.0.can_edit', false));
    $this->actingAs($p)->get('/rooms')->assertInertia(fn (Assert $a) => $a
        ->has('rooms', 1)->where('rooms.0.can_enter', true)->where('rooms.0.can_edit', true));
});

it('lists occupants once each with open presences, excluding observers and left users', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $t = User::factory()->teacher()->create(['first_name' => 'Tina', 'last_name' => 'Teach']);
    $s = User::factory()->student()->create(['first_name' => 'Sam', 'last_name' => 'Student']);
    $gone = User::factory()->student()->create();
    $p = User::factory()->principal()->create();
    $room = wedRoom($t, [$s, $gone]);
    $mk = fn ($u, $extra = []) => RoomPresence::create(array_merge([
        'room_id' => $room->id, 'user_id' => $u->id, 'livekit_identity' => 'u'.$u->id, 'joined_at' => now(),
    ], $extra));
    $mk($s, ['livekit_sid' => 'PA_tab1']);
    $mk($s, ['livekit_sid' => 'PA_tab2']);
    $mk($gone, ['left_at' => now()]);
    $mk($p, ['observer' => true]);

    $this->actingAs($t)->get('/rooms')->assertInertia(fn (Assert $a) => $a
        ->where('rooms.0.occupants', ['Sam Student']));
});

it('refuses to delete a room that has attendance', function () {
    $t = User::factory()->teacher()->create();
    $room = wedRoom($t);
    RoomPresence::create(['room_id' => $room->id, 'user_id' => $t->id, 'livekit_identity' => 'x', 'joined_at' => now()]);

    $this->actingAs($t)->delete("/rooms/{$room->id}")->assertStatus(422);
    expect(Room::find($room->id))->not->toBeNull();
});

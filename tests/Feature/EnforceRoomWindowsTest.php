<?php

use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use App\Services\LiveKit\RoomControl;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

class FakeRoomControl implements RoomControl
{
    public array $removed = [];

    public array $muted = [];

    public bool $failRemove = false;

    public function removeParticipant(string $room, string $identity): void
    {
        $this->removed[] = [$room, $identity];
        if ($this->failRemove) {
            throw new RuntimeException('participant not found');
        }
    }

    public function muteParticipant(string $room, string $identity): void
    {
        $this->muted[] = [$room, $identity];
    }
}

function fakeControl(): FakeRoomControl
{
    $fake = new FakeRoomControl;
    app()->instance(RoomControl::class, $fake);

    return $fake;
}

function enforceRoom(User $teacher, array $students = []): Room
{
    $room = new Room([
        'name' => 'Math 7', 'weekdays' => [3], 'start_time' => '08:00', 'end_time' => '09:00',
        'starts_on' => '2026-11-01', 'ends_on' => '2027-03-31',
    ]);
    $room->owner_id = $teacher->id;
    $room->livekit_name = 'room-'.uniqid();
    $room->save();
    $room->teachers()->attach($teacher->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);
    foreach ($students as $s) {
        $room->students()->attach($s->id, ['role' => 'student', 'added_on' => '2026-11-01']);
    }

    return $room;
}

function openPresence(Room $room, User $u, string $joined, bool $observer = false): RoomPresence
{
    return RoomPresence::create(['room_id' => $room->id, 'user_id' => $u->id, 'livekit_identity' => "u{$u->id}",
        'joined_at' => $joined, 'observer' => $observer]);
}

it('removes students after the window and closes at the window end', function () {
    $this->travelTo('2026-11-04 09:01:00'); // Wednesday
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);
    $sp = openPresence($room, $s, '2026-11-04 08:05:00');
    $tp = openPresence($room, $t, '2026-11-04 08:00:00');

    $this->artisan('rooms:enforce-windows')->assertSuccessful();

    expect($fake->removed)->toBe([[$room->livekit_name, "u{$s->id}"]])
        ->and($sp->fresh()->left_at->format('Y-m-d H:i'))->toBe('2026-11-04 09:00')
        ->and($tp->fresh()->left_at)->toBeNull();
});

it('leaves students alone during the window', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);
    $sp = openPresence($room, $s, '2026-11-04 08:05:00');

    $this->artisan('rooms:enforce-windows')->assertSuccessful();

    expect($fake->removed)->toBe([])->and($sp->fresh()->left_at)->toBeNull();
});

it('still closes the row when LiveKit fails to remove the participant', function () {
    $this->travelTo('2026-11-04 09:01:00');
    $fake = fakeControl();
    $fake->failRemove = true;
    $t = User::factory()->teacher()->create();
    [$a, $b] = User::factory()->student()->count(2)->create();
    $room = enforceRoom($t, [$a, $b]);
    $pa = openPresence($room, $a, '2026-11-04 08:05:00');
    $pb = openPresence($room, $b, '2026-11-04 08:06:00');

    $this->artisan('rooms:enforce-windows')->assertSuccessful();

    expect($pa->fresh()->left_at)->not->toBeNull()->and($pb->fresh()->left_at)->not->toBeNull();
});

it('gives zero minutes to a student who joined on a day with no window', function () {
    $this->travelTo('2026-11-05 10:00:00'); // Thursday
    fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);
    $sp = openPresence($room, $s, '2026-11-05 07:00:00');

    $this->artisan('rooms:enforce-windows');

    expect($sp->fresh()->left_at->format('Y-m-d H:i'))->toBe('2026-11-05 07:00');
});

it('closes any presence older than 12 hours', function () {
    $this->travelTo('2026-11-04 08:30:00');
    fakeControl();
    $t = User::factory()->teacher()->create();
    $p = User::factory()->principal()->create();
    $room = enforceRoom($t);
    $tp = openPresence($room, $t, '2026-11-03 19:00:00');
    $op = openPresence($room, $p, '2026-11-03 19:30:00', observer: true);
    $fresh = openPresence($room, $t, '2026-11-04 08:00:00');

    $this->artisan('rooms:enforce-windows');

    expect($tp->fresh()->left_at->format('Y-m-d H:i'))->toBe('2026-11-04 07:00')
        ->and($op->fresh()->left_at->format('Y-m-d H:i'))->toBe('2026-11-04 07:30')
        ->and($fresh->fresh()->left_at)->toBeNull();
});

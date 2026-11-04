<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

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

it('removes and closes a presence whose user left the roster mid-class', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t);
    $sp = openPresence($room, $s, '2026-11-04 08:05:00');

    $this->artisan('rooms:enforce-windows');

    expect($fake->removed)->toBe([[$room->livekit_name, "u{$s->id}"]])
        ->and($sp->fresh()->left_at->format('Y-m-d H:i'))->toBe('2026-11-04 08:30');
});

it('never sets left_at before joined_at', function () {
    $this->travelTo('2026-11-04 09:30:00');
    fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);
    $sp = openPresence($room, $s, '2026-11-04 09:10:00'); // joined after window end (stale token)

    $this->artisan('rooms:enforce-windows');

    expect($sp->fresh()->left_at->format('H:i'))->toBe('09:10');
});

it('checks rosters once per room, not once per presence', function () {
    $this->travelTo('2026-11-04 08:30:00');
    fakeControl();
    $t = User::factory()->teacher()->create();
    $students = User::factory()->student()->count(5)->create();
    $room = enforceRoom($t, $students->all());
    foreach ($students as $s) {
        openPresence($room, $s, '2026-11-04 08:05:00');
    }
    DB::enableQueryLog();
    $this->artisan('rooms:enforce-windows');
    $roster = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'room_user'));

    expect($roster)->toHaveCount(2);
});

it('closes every open session of a student after the window', function () {
    $this->travelTo('2026-11-04 09:01:00');
    fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);
    $a = openPresence($room, $s, '2026-11-04 08:05:00');
    $b = openPresence($room, $s, '2026-11-04 08:20:00');

    $this->artisan('rooms:enforce-windows')->assertSuccessful();

    expect($a->fresh()->left_at->format('H:i'))->toBe('09:00')->and($b->fresh()->left_at->format('H:i'))->toBe('09:00');
});

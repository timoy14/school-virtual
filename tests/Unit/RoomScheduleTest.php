<?php

use App\Models\Room;
use App\Models\RoomCancellation;
use App\Models\User;
use App\Services\RoomSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function scheduledRoom(): Room
{
    $owner = User::factory()->teacher()->create();

    return Room::forceCreate([
        'name' => 'Math', 'owner_id' => $owner->id, 'weekdays' => [1, 3, 5],
        'start_time' => '08:00:00', 'end_time' => '09:00:00',
        'starts_on' => '2026-11-02', 'ends_on' => '2026-11-30', 'livekit_name' => 'room-x',
    ]);
}

function at(string $s): CarbonImmutable
{
    return CarbonImmutable::parse($s, config('app.timezone'));
}

it('finds the current window with an exclusive end', function () {
    $s = new RoomSchedule(scheduledRoom());

    expect($s->currentWindow(at('2026-11-04 08:30')))->not->toBeNull()
        ->and($s->currentWindow(at('2026-11-04 08:00')))->not->toBeNull()
        ->and($s->currentWindow(at('2026-11-04 09:00')))->toBeNull()
        ->and($s->currentWindow(at('2026-11-04 07:59')))->toBeNull();
});

it('has no window on unscheduled days or outside the date range', function () {
    $s = new RoomSchedule(scheduledRoom());

    expect($s->windowOn(at('2026-11-03')))->toBeNull()
        ->and($s->windowOn(at('2026-10-30')))->toBeNull()
        ->and($s->windowOn(at('2026-12-02')))->toBeNull();
});

it('accepts input in any timezone', function () {
    $s = new RoomSchedule(scheduledRoom());
    // 2026-11-04 00:30 UTC = 08:30 Manila
    expect($s->currentWindow(CarbonImmutable::parse('2026-11-04 00:30', 'UTC')))->not->toBeNull();
});

it('computes the next opening', function () {
    $s = new RoomSchedule(scheduledRoom());

    expect($s->nextOpening(at('2026-11-03 10:00'))->equalTo(at('2026-11-04 08:00')))->toBeTrue()
        ->and($s->nextOpening(at('2026-11-04 07:00'))->equalTo(at('2026-11-04 08:00')))->toBeTrue()
        ->and($s->nextOpening(at('2026-11-04 08:30'))->equalTo(at('2026-11-06 08:00')))->toBeTrue()
        ->and($s->nextOpening(at('2026-11-30 10:00')))->toBeNull();
});

it('skips cancelled dates', function () {
    $room = scheduledRoom();
    RoomCancellation::create(['room_id' => $room->id, 'date' => '2026-11-04']);
    $s = new RoomSchedule($room);

    expect($s->windowOn(at('2026-11-04')))->toBeNull()
        ->and($s->nextOpening(at('2026-11-03 10:00'))->equalTo(at('2026-11-06 08:00')))->toBeTrue();
});

it('lists occurrences inclusively', function () {
    $room = scheduledRoom();
    $s = new RoomSchedule($room);
    $all = $s->occurrencesBetween(at('2026-11-02'), at('2026-11-08'));

    expect($all)->toHaveCount(3)
        ->and($all->pluck('date')->all())->toBe(['2026-11-02', '2026-11-04', '2026-11-06']);

    RoomCancellation::create(['room_id' => $room->id, 'date' => '2026-11-04']);
    expect((new RoomSchedule($room))->occurrencesBetween(at('2026-11-02'), at('2026-11-08')))->toHaveCount(2);
});

<?php

use App\Models\RoomPresence;
use App\Models\User;
use Carbon\CarbonImmutable;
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

function lkParticipant(User $u, string $sid, string $joined, ?string $metadata = null): array
{
    return ['identity' => "u{$u->id}", 'sid' => $sid,
        'joined_at' => CarbonImmutable::parse($joined, config('app.timezone'))->getTimestamp(), 'metadata' => $metadata];
}

it('reconcile closes open rows whose session LiveKit no longer has, keeping recent and still-present ones', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    [$gone, $recent, $here, $legacy] = User::factory()->student()->count(4)->create();
    $room = enforceRoom($t, [$gone, $recent, $here, $legacy]);
    $pGone = openPresence($room, $gone, '2026-11-04 08:05:00');
    $pGone->update(['livekit_sid' => 'PA_gone']);
    $pTeacher = openPresence($room, $t, '2026-11-04 08:00:00');
    $pRecent = openPresence($room, $recent, '2026-11-04 08:29:00');
    $pHere = openPresence($room, $here, '2026-11-04 08:06:00');
    $pHere->update(['livekit_sid' => 'PA_here']);
    $pLegacy = openPresence($room, $legacy, '2026-11-04 08:07:00'); // no sid: matched by identity
    $fake->participants = [$room->livekit_name => [
        lkParticipant($here, 'PA_here', '2026-11-04 08:06:00'),
        lkParticipant($legacy, 'PA_legacy', '2026-11-04 08:07:00'),
    ]];

    $this->artisan('rooms:enforce-windows')->assertSuccessful();

    expect($pGone->fresh()->left_at->format('H:i'))->toBe('08:30')
        ->and($pTeacher->fresh()->left_at->format('H:i'))->toBe('08:30')
        ->and($pRecent->fresh()->left_at)->toBeNull()
        ->and($pHere->fresh()->left_at)->toBeNull()
        ->and($pLegacy->fresh()->left_at)->toBeNull()
        ->and(RoomPresence::count())->toBe(5);
});

it('reconcile closes a missing student row no later than the window end', function () {
    $this->travelTo('2026-11-04 09:20:00');
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);
    $p = openPresence($room, $s, '2026-11-04 08:05:00');
    $fake->participants = [];

    $this->artisan('rooms:enforce-windows')->assertSuccessful();

    expect($p->fresh()->left_at->format('H:i'))->toBe('09:00');
});

it('reconcile opens rows for present participants that have none', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $p = User::factory()->principal()->create();
    $stranger = User::factory()->student()->create();
    $closed = User::factory()->student()->create();
    $room = enforceRoom($t, [$s, $closed]);
    RoomPresence::create(['room_id' => $room->id, 'user_id' => $closed->id, 'livekit_identity' => "u{$closed->id}",
        'livekit_sid' => 'PA_closed', 'joined_at' => '2026-11-04 08:00:00', 'left_at' => '2026-11-04 08:20:00']);
    $fake->participants = [$room->livekit_name => [
        lkParticipant($s, 'PA_s', '2026-11-04 08:10:00'),
        lkParticipant($p, 'PA_p', '2026-11-04 08:12:00', '{"observer":true}'),
        lkParticipant($stranger, 'PA_x', '2026-11-04 08:12:00'),
        lkParticipant($closed, 'PA_closed', '2026-11-04 08:00:00'),
        ['identity' => 'guest', 'sid' => 'PA_g', 'joined_at' => 0, 'metadata' => null],
        ['identity' => 'u999999', 'sid' => 'PA_u', 'joined_at' => 0, 'metadata' => null],
    ]];

    $this->artisan('rooms:enforce-windows')->assertSuccessful();

    $sp = RoomPresence::where('user_id', $s->id)->sole();
    $pp = RoomPresence::where('user_id', $p->id)->sole();
    expect($sp->livekit_sid)->toBe('PA_s')->and($sp->joined_at->format('H:i'))->toBe('08:10')
        ->and($sp->left_at)->toBeNull()->and($sp->observer)->toBeFalse()
        ->and($pp->observer)->toBeTrue()->and($pp->left_at)->toBeNull()
        ->and(RoomPresence::where('user_id', $stranger->id)->exists())->toBeFalse()
        ->and(RoomPresence::where('user_id', $closed->id)->count())->toBe(1)
        ->and(RoomPresence::count())->toBe(3);
});

it('reconcile skips a room when LiveKit errors and never closes its rows', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $bad = enforceRoom($t, [$s]);
    $good = enforceRoom($t, [$s]);
    $pBad = openPresence($bad, $s, '2026-11-04 08:05:00');
    $pGood = openPresence($good, $s, '2026-11-04 08:05:00');
    $fake->participants = [];
    $fake->listFails = [$bad->livekit_name];

    $this->artisan('rooms:enforce-windows')->assertSuccessful();

    expect($pBad->fresh()->left_at)->toBeNull()->and($pGood->fresh()->left_at)->not->toBeNull();
});

it('reconcile does nothing when LiveKit is not configured', function () {
    $this->travelTo('2026-11-04 08:30:00');
    fakeControl(); // participants null -> LiveKitNotConfigured
    $t = User::factory()->teacher()->create();
    $room = enforceRoom($t);
    $p = openPresence($room, $t, '2026-11-04 08:00:00');

    $this->artisan('rooms:enforce-windows')->assertSuccessful();

    expect($p->fresh()->left_at)->toBeNull();
});

<?php

use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use App\Services\RoomAccess;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function joinRoom(User $owner, array $students = []): Room
{
    $room = new Room([
        'name' => 'Math 7', 'weekdays' => [3], 'start_time' => '08:00', 'end_time' => '09:00',
        'starts_on' => '2026-11-01', 'ends_on' => '2027-03-31',
    ]);
    $room->owner_id = $owner->id;
    $room->livekit_name = 'room-'.uniqid();
    $room->save();
    $room->teachers()->attach($owner->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);
    foreach ($students as $s) {
        $room->students()->attach($s->id, ['role' => 'student', 'added_on' => '2026-11-01']);
    }

    return $room;
}

function grants(string $jwt): object
{
    return JWT::decode($jwt, new Key(config('livekit.api_secret'), 'HS256'))->video;
}

function present(Room $room, User $u, bool $observer = false): void
{
    RoomPresence::create(['room_id' => $room->id, 'user_id' => $u->id, 'livekit_identity' => "u{$u->id}",
        'joined_at' => now(), 'observer' => $observer]);
}

it('gives a rostered student a no-screen-share token inside the window', function () {
    $this->travelTo('2026-11-04 08:30:00'); // Wednesday
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = joinRoom($t, [$s]);

    $res = $this->actingAs($s)->postJson("/rooms/{$room->id}/join")->assertOk()
        ->assertJsonPath('identity', "u{$s->id}")
        ->assertJsonPath('observer', false)
        ->assertJsonPath('url', 'wss://test.livekit.invalid')
        ->assertJsonPath('closes_at', fn ($v) => str_starts_with($v, '2026-11-04T09:00:00'));

    $g = grants($res->json('token'));
    expect($g->canPublishSources)->not->toContain('screen_share')
        ->and($g->room)->toBe($room->livekit_name);
});

it('locks a student out at the window end', function () {
    $this->travelTo('2026-11-04 09:00:00');
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = joinRoom($t, [$s]);

    $this->actingAs($s)->postJson("/rooms/{$room->id}/join")->assertForbidden()->assertJson(['reason' => 'locked']);
});

it('rejects an unrostered student', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $room = joinRoom(User::factory()->teacher()->create());

    $this->actingAs(User::factory()->student()->create())->postJson("/rooms/{$room->id}/join")
        ->assertForbidden()->assertJson(['reason' => 'not_assigned']);
});

it('lets the teacher in on a non-class day with screen share', function () {
    $this->travelTo('2026-11-03 15:00:00'); // Tuesday
    $t = User::factory()->teacher()->create();
    $room = joinRoom($t);

    $res = $this->actingAs($t)->postJson("/rooms/{$room->id}/join")->assertOk()->assertJsonPath('closes_at', null);

    expect(grants($res->json('token'))->canPublishSources)->toContain('screen_share');
});

it('lets the principal observe without publishing', function () {
    $this->travelTo('2026-11-03 15:00:00');
    $room = joinRoom(User::factory()->teacher()->create());

    $res = $this->actingAs(User::factory()->principal()->create())->postJson("/rooms/{$room->id}/join")
        ->assertOk()->assertJsonPath('observer', true);

    expect(grants($res->json('token'))->canPublish)->toBeFalse();
});

it('returns 409 full for a student when 11 are present, but admits the principal', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = joinRoom($t, [$s]);
    present($room, $t);
    User::factory()->student()->count(10)->create()->each(fn ($u) => present($room, $u));

    $this->actingAs($s)->postJson("/rooms/{$room->id}/join")->assertStatus(409)->assertJson(['reason' => 'full']);
    $this->actingAs(User::factory()->principal()->create())->postJson("/rooms/{$room->id}/join")->assertOk();
});

it('does not count observers or closed presences toward capacity, and lets a present user rejoin', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = joinRoom($t, [$s]);
    present($room, User::factory()->principal()->create(), observer: true);
    User::factory()->student()->count(9)->create()->each(fn ($u) => present($room, $u));
    $gone = User::factory()->student()->create();
    present($room, $gone);
    RoomPresence::where('user_id', $gone->id)->update(['left_at' => now()]);

    $this->actingAs($s)->postJson("/rooms/{$room->id}/join")->assertOk(); // 9 present + s = 10

    present($room, $s);
    present($room, $t); // now 11 including s
    $this->actingAs($s)->postJson("/rooms/{$room->id}/join")->assertOk(); // already present
});

it('refuses a pending student at both the middleware and RoomAccess', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $s = User::factory()->student()->pending()->create();
    $room = joinRoom(User::factory()->teacher()->create(), [$s]);

    $this->actingAs($s)->postJson("/rooms/{$room->id}/join")->assertRedirect('/pending');

    $r = app(RoomAccess::class)->check($s, $room, CarbonImmutable::now());
    expect($r->allowed)->toBeFalse()->and($r->reason)->toBe('inactive');
});

it('refuses a deactivated user in RoomAccess', function () {
    $s = User::factory()->student()->deactivated()->create();
    $room = joinRoom(User::factory()->teacher()->create(), [$s]);

    expect(app(RoomAccess::class)->check($s, $room, CarbonImmutable::now())->reason)->toBe('inactive');
});

it('requires login to join', function () {
    $room = joinRoom(User::factory()->teacher()->create());

    $this->postJson("/rooms/{$room->id}/join")->assertUnauthorized();
});

it('renders the live page for a teacher', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $t = User::factory()->teacher()->create();
    $room = joinRoom($t);

    $this->actingAs($t)->get("/rooms/{$room->id}")->assertInertia(fn (Assert $p) => $p
        ->component('Rooms/Live')
        ->where('room.id', $room->id)
        ->where('room.name', 'Math 7')
        ->where('room.schedule_label', 'Wed 8:00 AM – 9:00 AM')
        ->where('room.is_teacher', true)
        ->where('room.is_observer', false)
        ->where('room.identity', "u{$t->id}")
        ->where('room.closes_at', fn ($v) => str_starts_with($v, '2026-11-04T09:00:00')));
});

it('renders the live page for a student with the window close time', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $s = User::factory()->student()->create();
    $room = joinRoom(User::factory()->teacher()->create(), [$s]);

    $this->actingAs($s)->get("/rooms/{$room->id}")->assertInertia(fn (Assert $p) => $p
        ->component('Rooms/Live')
        ->where('room.is_teacher', false)
        ->where('room.is_observer', false)
        ->where('room.identity', "u{$s->id}")
        ->where('room.closes_at', fn ($v) => str_starts_with($v, '2026-11-04T09:00:00')));
});

it('redirects a locked student to the room list with a flash', function () {
    $this->travelTo('2026-11-03 08:30:00');
    $s = User::factory()->student()->create();
    $room = joinRoom(User::factory()->teacher()->create(), [$s]);

    $this->actingAs($s)->get("/rooms/{$room->id}")->assertRedirect('/rooms')
        ->assertSessionHas('status', "This room isn't open yet.");
});

it('forbids an unrostered student from the live page', function () {
    $room = joinRoom(User::factory()->teacher()->create());

    $this->actingAs(User::factory()->student()->create())->get("/rooms/{$room->id}")->assertForbidden();
});

it('shows the principal as observer on the live page', function () {
    $room = joinRoom(User::factory()->teacher()->create());

    $this->actingAs(User::factory()->principal()->create())->get("/rooms/{$room->id}")
        ->assertInertia(fn (Assert $p) => $p->component('Rooms/Live')->where('room.is_observer', true)->where('room.is_teacher', false));
});

it('still serves /rooms/create before the {room} route', function () {
    $this->actingAs(User::factory()->teacher()->create())->get('/rooms/create')
        ->assertInertia(fn (Assert $p) => $p->component('Rooms/Form'));
});

it('clips a student token to the window end but not a teacher token', function () {
    $this->travelTo('2026-11-04 08:59:50');
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = joinRoom($t, [$s]);
    $ttl = function ($u) use ($room) {
        $j = JWT::decode($this->actingAs($u)->postJson("/rooms/{$room->id}/join")->assertOk()->json('token'), new Key(config('livekit.api_secret'), 'HS256'));

        return $j->exp - $j->nbf;
    };

    expect($ttl($s))->toBe(10)->and($ttl($t))->toBe(600);

    $this->travelTo('2026-11-04 08:30:00');
    expect($ttl($s))->toBe(600);
});

it('returns 503 not_configured instead of a 500 when the secret is too short', function () {
    $this->travelTo('2026-11-04 08:30:00');
    config(['livekit.api_secret' => 'short']);
    $t = User::factory()->teacher()->create();
    $room = joinRoom($t);

    $this->actingAs($t)->postJson("/rooms/{$room->id}/join")->assertStatus(503)->assertJson(['reason' => 'not_configured']);
});

it('counts a user with two open sessions once toward capacity', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = joinRoom($t, [$s]);
    present($room, $t);
    present($room, $t);
    User::factory()->student()->count(9)->create()->each(fn ($u) => present($room, $u));

    $this->actingAs($s)->postJson("/rooms/{$room->id}/join")->assertOk();
});

it('rejects a student removed from the roster', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $s = User::factory()->student()->create();
    $room = joinRoom(User::factory()->teacher()->create(), [$s]);
    $room->studentsIncludingRemoved()->updateExistingPivot($s->id, ['removed_on' => '2026-11-04']);

    $this->actingAs($s)->postJson("/rooms/{$room->id}/join")->assertForbidden()->assertJson(['reason' => 'not_assigned']);
});

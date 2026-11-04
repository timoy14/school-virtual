<?php

use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use App\Services\LiveKit\WebhookVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

function fakeVerifier(?array $event): void
{
    app()->bind(WebhookVerifier::class, fn () => new class($event) implements WebhookVerifier
    {
        public function __construct(private ?array $event) {}

        public function verify(string $body, ?string $auth): array
        {
            if ($this->event === null) {
                throw new RuntimeException('bad signature');
            }

            return $this->event + ['id' => '', 'event' => '', 'room' => null, 'identity' => null, 'sid' => null, 'metadata' => null, 'created_at' => 0];
        }
    });
}

function hookRoom(): Room
{
    $owner = User::factory()->teacher()->create();
    $room = new Room(['name' => 'Math', 'weekdays' => [3], 'start_time' => '08:00', 'end_time' => '09:00',
        'starts_on' => '2026-11-01', 'ends_on' => '2027-03-31']);
    $room->owner_id = $owner->id;
    $room->livekit_name = 'room-'.uniqid();
    $room->save();

    return $room;
}

function hook(): TestResponse
{
    return test()->postJson('/livekit/webhook', ['x' => 1], ['Authorization' => 'tok']);
}

it('rejects a bad signature with 401 and writes nothing', function () {
    fakeVerifier(null);
    hook()->assertUnauthorized();
    expect(RoomPresence::count())->toBe(0);
});

it('creates a presence on join using the event time', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    fakeVerifier(['event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => "u{$u->id}",
        'metadata' => json_encode(['observer' => false]), 'created_at' => 1793000000]);

    hook()->assertNoContent();

    $p = RoomPresence::sole();
    expect($p->room_id)->toBe($room->id)->and($p->user_id)->toBe($u->id)
        ->and($p->livekit_identity)->toBe("u{$u->id}")
        ->and($p->joined_at->getTimestamp())->toBe(1793000000)
        ->and($p->left_at)->toBeNull()->and($p->observer)->toBeFalse();
});

it('stores observer from metadata and defaults false on bad metadata', function () {
    $room = hookRoom();
    $p = User::factory()->create();
    $s = User::factory()->student()->create();
    fakeVerifier(['event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => "u{$p->id}",
        'metadata' => '{"observer":true}', 'created_at' => 1793000000]);
    hook()->assertNoContent();
    fakeVerifier(['event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => "u{$s->id}",
        'metadata' => 'not json', 'created_at' => 1793000000]);
    hook()->assertNoContent();

    expect(RoomPresence::where('user_id', $p->id)->value('observer'))->toBeTrue()
        ->and(RoomPresence::where('user_id', $s->id)->value('observer'))->toBeFalse();
});

it('uses now when created_at is missing', function () {
    $this->travelTo('2026-11-04 08:30:00');
    $room = hookRoom();
    $u = User::factory()->student()->create();
    fakeVerifier(['event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => "u{$u->id}"]);
    hook()->assertNoContent();
    expect(RoomPresence::sole()->joined_at->format('Y-m-d H:i'))->toBe('2026-11-04 08:30');
});

it('does not duplicate an open presence on repeated join', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    fakeVerifier(['event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => "u{$u->id}", 'created_at' => 1793000000]);
    hook();
    hook()->assertNoContent();
    expect(RoomPresence::count())->toBe(1);
});

it('closes the open presence on leave and allows a rejoin', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    $base = ['room' => $room->livekit_name, 'identity' => "u{$u->id}"];
    fakeVerifier($base + ['event' => 'participant_joined', 'created_at' => 1793000000]);
    hook();
    fakeVerifier($base + ['event' => 'participant_left', 'created_at' => 1793000600]);
    hook()->assertNoContent();
    expect(RoomPresence::sole()->left_at->getTimestamp())->toBe(1793000600);

    fakeVerifier($base + ['event' => 'participant_joined', 'created_at' => 1793000700]);
    hook();
    expect(RoomPresence::count())->toBe(2)->and(RoomPresence::open()->count())->toBe(1);
});

it('ignores leave with no open presence', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    fakeVerifier(['event' => 'participant_left', 'room' => $room->livekit_name, 'identity' => "u{$u->id}", 'created_at' => 1793000600]);
    hook()->assertNoContent();
    expect(RoomPresence::count())->toBe(0);
});

it('closes all open presences on room_finished only for that room', function () {
    $room = hookRoom();
    $other = hookRoom();
    $a = User::factory()->student()->create();
    $b = User::factory()->student()->create();
    foreach ([[$room, $a], [$room, $b], [$other, $a]] as [$r, $u]) {
        RoomPresence::create(['room_id' => $r->id, 'user_id' => $u->id, 'livekit_identity' => "u{$u->id}", 'joined_at' => CarbonImmutable::createFromTimestamp(1793000000, config('app.timezone'))]);
    }
    fakeVerifier(['event' => 'room_finished', 'room' => $room->livekit_name, 'created_at' => 1793003600]);
    hook()->assertNoContent();

    expect(RoomPresence::where('room_id', $room->id)->open()->count())->toBe(0)
        ->and(RoomPresence::where('room_id', $other->id)->open()->count())->toBe(1);
});

it('ignores unknown rooms, bad identities and unknown users with 204', function () {
    $room = hookRoom();
    fakeVerifier(['event' => 'participant_joined', 'room' => 'nope', 'identity' => 'u1']);
    hook()->assertNoContent();
    foreach (['guest-1', 'u99999', 'u1x', null] as $id) {
        fakeVerifier(['event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => $id]);
        hook()->assertNoContent();
    }
    expect(RoomPresence::count())->toBe(0);
});

it('does not require CSRF and needs no login', function () {
    fakeVerifier(['event' => 'room_started']);
    $this->post('/livekit/webhook', [], ['Authorization' => 'tok'])->assertNoContent();
});

it('does not open a stale row when left arrives before a delayed joined', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    $base = ['room' => $room->livekit_name, 'identity' => "u{$u->id}"];
    fakeVerifier($base + ['event' => 'participant_left', 'created_at' => 1793000600]);
    hook();
    fakeVerifier($base + ['event' => 'participant_joined', 'created_at' => 1793000000]);
    hook()->assertNoContent();
    expect(RoomPresence::open()->count())->toBe(0);
});

it('does not reopen when a joined is replayed after its left', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    $base = ['room' => $room->livekit_name, 'identity' => "u{$u->id}"];
    fakeVerifier($base + ['event' => 'participant_joined', 'created_at' => 1793000000]);
    hook();
    fakeVerifier($base + ['event' => 'participant_left', 'created_at' => 1793000600]);
    hook();
    fakeVerifier($base + ['event' => 'participant_joined', 'created_at' => 1793000000]);
    hook();
    expect(RoomPresence::count())->toBe(1)->and(RoomPresence::open()->count())->toBe(0);
});

it('processes the same event id only once', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    fakeVerifier(['id' => 'EV_1', 'event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => "u{$u->id}", 'created_at' => 1793000000]);
    hook();
    RoomPresence::query()->delete();
    hook()->assertNoContent();
    expect(RoomPresence::count())->toBe(0);
});

it('ignores a delayed left from an earlier session and room_finished before joined', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    RoomPresence::create(['room_id' => $room->id, 'user_id' => $u->id, 'livekit_identity' => "u{$u->id}", 'joined_at' => CarbonImmutable::createFromTimestamp(1793001000, config('app.timezone'))]);
    fakeVerifier(['event' => 'participant_left', 'room' => $room->livekit_name, 'identity' => "u{$u->id}", 'created_at' => 1793000500]);
    hook()->assertNoContent();
    fakeVerifier(['event' => 'room_finished', 'room' => $room->livekit_name, 'created_at' => 1793000500]);
    hook()->assertNoContent();
    expect(RoomPresence::open()->count())->toBe(1);
});

it('logs a warning when verification fails', function () {
    Log::spy();
    fakeVerifier(null);
    hook()->assertUnauthorized();
    Log::shouldHaveReceived('warning')->once();
});

it('processes a retried event id after a failed first attempt', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    fakeVerifier(['id' => 'EV_9', 'event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => "u{$u->id}", 'created_at' => 1793000000]);
    $failed = false;
    RoomPresence::creating(function () use (&$failed) {
        if (! $failed) {
            $failed = true;
            throw new RuntimeException('db down');
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => hook())->toThrow(RuntimeException::class);
    expect(RoomPresence::count())->toBe(0);

    hook()->assertNoContent();
    expect(RoomPresence::count())->toBe(1);
});

it('creates a new open row when a user leaves at 08:10 and rejoins at 08:20', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    $base = ['room' => $room->livekit_name, 'identity' => "u{$u->id}"];
    $t = CarbonImmutable::parse('2026-11-04 08:00', config('app.timezone'));
    fakeVerifier($base + ['event' => 'participant_joined', 'created_at' => $t->getTimestamp()]);
    hook();
    fakeVerifier($base + ['event' => 'participant_left', 'created_at' => $t->addMinutes(10)->getTimestamp()]);
    hook();
    fakeVerifier($base + ['event' => 'participant_joined', 'created_at' => $t->addMinutes(20)->getTimestamp()]);
    hook();
    expect(RoomPresence::count())->toBe(2)->and(RoomPresence::open()->count())->toBe(1);
});

it('keeps the new session open when left(old sid) and joined(new sid) land in the same second', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    $base = ['room' => $room->livekit_name, 'identity' => "u{$u->id}"];
    fakeVerifier($base + ['event' => 'participant_joined', 'sid' => 'PA_old', 'created_at' => 1793000000]);
    hook();
    fakeVerifier($base + ['event' => 'participant_left', 'sid' => 'PA_old', 'created_at' => 1793000600]);
    hook()->assertNoContent();
    fakeVerifier($base + ['event' => 'participant_joined', 'sid' => 'PA_new', 'created_at' => 1793000600]);
    hook()->assertNoContent();

    expect(RoomPresence::open()->pluck('livekit_sid')->all())->toBe(['PA_new'])
        ->and(RoomPresence::where('livekit_sid', 'PA_old')->sole()->left_at->getTimestamp())->toBe(1793000600);
});

it('keeps the new session open when joined(new sid) arrives before left(old sid)', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    $base = ['room' => $room->livekit_name, 'identity' => "u{$u->id}"];
    fakeVerifier($base + ['event' => 'participant_joined', 'sid' => 'PA_old', 'created_at' => 1793000000]);
    hook();
    fakeVerifier($base + ['event' => 'participant_joined', 'sid' => 'PA_new', 'created_at' => 1793000600]);
    hook()->assertNoContent();
    fakeVerifier($base + ['event' => 'participant_left', 'sid' => 'PA_old', 'created_at' => 1793000600]);
    hook()->assertNoContent();

    expect(RoomPresence::open()->pluck('livekit_sid')->all())->toBe(['PA_new'])
        ->and(RoomPresence::count())->toBe(2);
});

it('is idempotent per sid and ignores a delayed join after its own leave', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    $base = ['room' => $room->livekit_name, 'identity' => "u{$u->id}", 'sid' => 'PA_1'];
    fakeVerifier($base + ['event' => 'participant_joined', 'created_at' => 1793000000]);
    hook();
    hook();
    expect(RoomPresence::count())->toBe(1);

    $other = hookRoom();
    $b = ['room' => $other->livekit_name, 'identity' => "u{$u->id}", 'sid' => 'PA_2'];
    fakeVerifier($b + ['event' => 'participant_left', 'created_at' => 1793000600]);
    hook();
    fakeVerifier($b + ['event' => 'participant_joined', 'created_at' => 1793000000]);
    hook();
    expect(RoomPresence::where('room_id', $other->id)->count())->toBe(0);
});

it('stores the sid on the presence', function () {
    $room = hookRoom();
    $u = User::factory()->student()->create();
    fakeVerifier(['event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => "u{$u->id}", 'sid' => 'PA_x', 'created_at' => 1793000000]);
    hook();
    expect(RoomPresence::sole()->livekit_sid)->toBe('PA_x');
});

it('is not rate limited: 700 webhook calls in a minute all succeed', function () {
    fakeVerifier(['event' => 'track_published']);
    for ($i = 0; $i < 700; $i++) {
        $status = hook()->status();
        if ($status !== 204) {
            break;
        }
    }
    expect($status)->toBe(204);
});

it('does not start a session or track a site session for webhooks', function () {
    config(['session.driver' => 'database']);
    $room = hookRoom();
    $u = User::factory()->student()->create();
    fakeVerifier(['event' => 'participant_joined', 'room' => $room->livekit_name, 'identity' => "u{$u->id}", 'created_at' => 1793000000]);

    hook()->assertNoContent()->assertCookieMissing(config('session.cookie'));

    expect(DB::table('sessions')->count())->toBe(0)->and(DB::table('site_sessions')->count())->toBe(0);
});

it('returns 204 for ignored event types without touching the dedupe cache', function () {
    $room = hookRoom();
    fakeVerifier(['id' => 'EV_tp', 'event' => 'track_published', 'room' => $room->livekit_name, 'identity' => 'u1']);
    hook()->assertNoContent();
    expect(Cache::has('livekit:webhook:EV_tp'))->toBeFalse();
});

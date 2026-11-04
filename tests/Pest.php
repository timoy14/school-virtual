<?php

use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use App\Services\LiveKit\LiveKitNotConfigured;
use App\Services\LiveKit\RoomControl;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Contracts\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

class FakeRoomControl implements RoomControl
{
    public array $removed = [];

    public array $muted = [];

    public bool $failRemove = false;

    public ?Throwable $muteError = null;

    /** @var array<string, list<array{identity: string, sid: string, joined_at: int, metadata: ?string}>>|null null = LiveKit not configured */
    public ?array $participants = null;

    /** @var list<string> rooms whose listParticipants call fails */
    public array $listFails = [];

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
        if ($this->muteError) {
            throw $this->muteError;
        }
    }

    public function listParticipants(string $room): array
    {
        if (in_array($room, $this->listFails, true)) {
            throw new RuntimeException('livekit unavailable');
        }
        if ($this->participants === null) {
            throw new LiveKitNotConfigured('not configured');
        }

        return $this->participants[$room] ?? [];
    }
}

function fakeControl(): FakeRoomControl
{
    $fake = new FakeRoomControl;
    app()->instance(RoomControl::class, $fake);

    return $fake;
}

function enforceRoom(User $teacher, array $students = [], array $overrides = []): Room
{
    $room = new Room(array_merge([
        'name' => 'Math 7', 'weekdays' => [3], 'start_time' => '08:00', 'end_time' => '09:00',
        'starts_on' => '2026-11-01', 'ends_on' => '2027-03-31',
    ], $overrides));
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

function useThrowingBroadcaster(): void
{
    Broadcast::extend('throwing', fn () => new class extends NullBroadcaster
    {
        public function broadcast(array $channels, $event, array $payload = []): void
        {
            throw new BroadcastException('reverb down');
        }
    });
    config(['broadcasting.default' => 'throwing', 'broadcasting.connections.throwing' => ['driver' => 'throwing']]);
}

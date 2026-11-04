<?php

namespace App\Console\Commands;

use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use App\Services\LiveKit\LiveKitNotConfigured;
use App\Services\LiveKit\RoomControl;
use App\Services\RoomSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class EnforceRoomWindows extends Command
{
    protected $signature = 'rooms:enforce-windows';

    protected $description = 'Reconcile presences with LiveKit, remove students outside class time and close stale presences';

    private const STALE_HOURS = 12;

    /** Rows younger than this are left alone: their webhook may still be in flight. */
    private const RECONCILE_GRACE_MINUTES = 2;

    /** @var array<int, array{schedule: RoomSchedule, teacherIds: array<int, int>, studentIds: array<int, int>}> */
    private array $contexts = [];

    public function handle(RoomControl $control): int
    {
        $this->contexts = [];
        $now = CarbonImmutable::now(config('app.timezone'));
        $this->reconcile($control, $now);

        $presences = RoomPresence::query()->open()->with('room.cancellations:id,room_id,date')->get();

        foreach ($presences as $presence) {
            $room = $presence->room;
            ['schedule' => $schedule, 'teacherIds' => $teacherIds, 'studentIds' => $studentIds] = $this->roomContext($room);
            $joined = CarbonImmutable::instance($presence->joined_at);

            if (! $presence->observer && ! isset($teacherIds[$presence->user_id]) && ! isset($studentIds[$presence->user_id])) {
                // Neither teacher nor student (e.g. removed from the roster mid-class): remove now.
                $this->closePresence($presence, max($joined, $now), $control);

                continue;
            }

            if (isset($studentIds[$presence->user_id]) && ! $presence->observer) {
                // Class time is over (or never started today), or still open after 12h (e.g. joined
                // yesterday, missed webhook): remove and close at the window end.
                if ($schedule->currentWindow($now) === null || $this->isStale($joined, $now)) {
                    $this->closePresence($presence, $this->studentLeftAt($schedule, $joined, $now), $control);
                }

                continue;
            }

            // Safety net for teachers/observers: close 12h after joining.
            if ($this->isStale($joined, $now)) {
                $this->closePresence($presence, $joined->addHours(self::STALE_HOURS));
            }
        }

        return self::SUCCESS;
    }

    private function isStale(CarbonImmutable $joined, CarbonImmutable $now): bool
    {
        return $joined->addHours(self::STALE_HOURS)->lessThanOrEqualTo($now);
    }

    /**
     * Per-room schedule and current roster ids, built once per run.
     *
     * @return array{schedule: RoomSchedule, teacherIds: array<int, int>, studentIds: array<int, int>}
     */
    private function roomContext(Room $room): array
    {
        return $this->contexts[$room->id] ??= [
            'schedule' => new RoomSchedule($room),
            'teacherIds' => array_flip($room->teachers()->pluck('users.id')->all()),
            'studentIds' => array_flip($room->students()->pluck('users.id')->all()),
        ];
    }

    /** Close a presence row, first removing the participant from LiveKit when a control is given. */
    private function closePresence(RoomPresence $presence, CarbonImmutable $leftAt, ?RoomControl $remove = null): void
    {
        if ($remove) {
            $this->remove($remove, $presence->room->livekit_name, $presence->livekit_identity);
        }
        $presence->update(['left_at' => $leftAt]);
    }

    /** Repair presence rows from LiveKit's participant list, for webhooks that never arrived. */
    private function reconcile(RoomControl $control, CarbonImmutable $now): void
    {
        $today = $now->toDateString();
        $withOpen = RoomPresence::query()->open()->distinct()->pluck('room_id');
        $rooms = Room::query()
            ->with('cancellations:id,room_id,date')
            ->whereIn('id', $withOpen)
            ->orWhere(fn ($q) => $q->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today))
            ->get()
            ->filter(fn (Room $room) => $withOpen->contains($room->id) || (new RoomSchedule($room))->currentWindow($now) !== null);

        foreach ($rooms as $room) {
            try {
                $participants = $control->listParticipants($room->livekit_name);
            } catch (LiveKitNotConfigured) {
                return;
            } catch (Throwable $e) {
                // Never close rows on an API error: we don't know who is there.
                report($e);

                continue;
            }

            DB::transaction(fn () => $this->reconcileRoom($room, $participants, $now));
        }
    }

    /** @param list<array{identity: string, sid: string, joined_at: int, metadata: ?string}> $participants */
    private function reconcileRoom(Room $room, array $participants, CarbonImmutable $now): void
    {
        Room::whereKey($room->id)->lockForUpdate()->first();

        ['schedule' => $schedule, 'teacherIds' => $teachers, 'studentIds' => $students] = $this->roomContext($room);
        $sids = array_flip(array_filter(array_column($participants, 'sid')));
        $identities = array_flip(array_column($participants, 'identity'));
        $cutoff = $now->subMinutes(self::RECONCILE_GRACE_MINUTES);

        foreach (RoomPresence::where('room_id', $room->id)->open()->get() as $presence) {
            $joined = CarbonImmutable::instance($presence->joined_at);
            $present = $presence->livekit_sid
                ? isset($sids[$presence->livekit_sid])
                : isset($identities[$presence->livekit_identity]);
            if ($present || $joined->greaterThanOrEqualTo($cutoff)) {
                continue;
            }

            $isStudent = isset($students[$presence->user_id]) && ! $presence->observer;
            $this->closePresence($presence, $isStudent ? $this->studentLeftAt($schedule, $joined, $now) : max($joined, $now));
        }

        $userIds = collect($participants)
            ->filter(fn (array $p) => $p['sid'] !== '' && preg_match('/^u(\d+)$/', $p['identity']))
            ->map(fn (array $p) => (int) substr($p['identity'], 1))
            ->unique()->values();
        $users = User::whereIn('id', $userIds)->get()->keyBy('id');
        // Every sid already recorded for these users in this room, and who has an open row with no sid yet.
        $known = RoomPresence::where('room_id', $room->id)->whereIn('user_id', $userIds)->get(['user_id', 'livekit_sid', 'left_at']);
        $knownSids = $known->pluck('livekit_sid')->filter()->flip()->all();
        $openWithoutSid = $known->filter(fn (RoomPresence $r) => $r->left_at === null && $r->livekit_sid === null)
            ->pluck('user_id')->flip()->all();

        foreach ($participants as $p) {
            if (! preg_match('/^u(\d+)$/', $p['identity'], $m) || $p['sid'] === '') {
                continue;
            }
            $user = $users->get((int) $m[1]);
            if (! $user
                || isset($knownSids[$p['sid']])
                || isset($openWithoutSid[$user->id])
                || Cache::has(RoomPresence::leftCacheKey($room->id, "sid:{$p['sid']}"))) {
                continue;
            }

            $meta = json_decode($p['metadata'] ?? '', true);
            $observer = is_array($meta) && ($meta['observer'] ?? false) === true;
            $allowed = $observer ? $user->isPrincipal() : isset($teachers[$user->id]) || isset($students[$user->id]);
            if (! $allowed) {
                continue;
            }

            RoomPresence::create([
                'room_id' => $room->id,
                'user_id' => $user->id,
                'livekit_identity' => $p['identity'],
                'livekit_sid' => $p['sid'],
                'joined_at' => $p['joined_at'] > 0
                    ? CarbonImmutable::createFromTimestamp($p['joined_at'], config('app.timezone'))
                    : $now,
                'observer' => $observer,
            ]);
            $knownSids[$p['sid']] = true;
        }
    }

    /** min(now, window end on the joined day); joined_at itself if there was no window that day (0 minutes). */
    private function studentLeftAt(RoomSchedule $schedule, CarbonImmutable $joined, CarbonImmutable $now): CarbonImmutable
    {
        $window = $schedule->windowOn($joined);

        return $window ? max($joined, min($now, $window['end'])) : $joined;
    }

    private function remove(RoomControl $control, string $room, string $identity): void
    {
        try {
            $control->removeParticipant($room, $identity);
        } catch (Throwable $e) {
            // Participant may already be gone; never block closing the row.
            report($e);
        }
    }
}

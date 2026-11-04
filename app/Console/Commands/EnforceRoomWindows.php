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

    public function handle(RoomControl $control): int
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $this->reconcile($control, $now);

        $schedules = [];
        $rosters = [];

        $presences = RoomPresence::query()->open()->with('room.cancellations:id,room_id,date')->get();

        foreach ($presences as $presence) {
            $room = $presence->room;
            $schedule = $schedules[$room->id] ??= new RoomSchedule($room);
            $joined = CarbonImmutable::instance($presence->joined_at);

            $roster = $rosters[$room->id] ??= [
                'teachers' => array_flip($room->teachers()->pluck('users.id')->all()),
                'students' => array_flip($room->students()->pluck('users.id')->all()),
            ];

            if (! $presence->observer && ! isset($roster['teachers'][$presence->user_id])
                && ! isset($roster['students'][$presence->user_id])) {
                // Neither teacher nor student (e.g. removed from the roster mid-class): remove now.
                $this->remove($control, $room->livekit_name, $presence->livekit_identity);
                $presence->update(['left_at' => max($joined, $now)]);

                continue;
            }

            $isStudent = isset($roster['students'][$presence->user_id]) && ! $presence->observer;

            if ($isStudent) {
                // Rule 1: class time is over (or never started today) -> remove and close at the window end.
                if ($schedule->currentWindow($now) === null) {
                    $this->remove($control, $room->livekit_name, $presence->livekit_identity);
                    $presence->update(['left_at' => $this->studentLeftAt($schedule, $joined, $now)]);

                    continue;
                }

                // Safety net: still open after 12h (e.g. joined yesterday, missed webhook).
                if ($joined->addHours(self::STALE_HOURS)->lessThanOrEqualTo($now)) {
                    $this->remove($control, $room->livekit_name, $presence->livekit_identity);
                    $presence->update(['left_at' => $this->studentLeftAt($schedule, $joined, $now)]);
                }

                continue;
            }

            // Safety net for teachers/observers: close 12h after joining.
            if ($joined->addHours(self::STALE_HOURS)->lessThanOrEqualTo($now)) {
                $presence->update(['left_at' => $joined->addHours(self::STALE_HOURS)]);
            }
        }

        return self::SUCCESS;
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

        $schedule = new RoomSchedule($room);
        $teachers = array_flip($room->teachers()->pluck('users.id')->all());
        $students = array_flip($room->students()->pluck('users.id')->all());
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
            $presence->update(['left_at' => $isStudent ? $this->studentLeftAt($schedule, $joined, $now) : max($joined, $now)]);
        }

        foreach ($participants as $p) {
            if (! preg_match('/^u(\d+)$/', $p['identity'], $m) || $p['sid'] === '') {
                continue;
            }
            $user = User::find((int) $m[1]);
            $mine = RoomPresence::where('room_id', $room->id)->where('user_id', $user?->id);
            if (! $user
                || (clone $mine)->where('livekit_sid', $p['sid'])->exists()
                || (clone $mine)->open()->whereNull('livekit_sid')->exists()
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

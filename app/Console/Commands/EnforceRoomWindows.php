<?php

namespace App\Console\Commands;

use App\Models\RoomPresence;
use App\Services\LiveKit\RoomControl;
use App\Services\RoomSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class EnforceRoomWindows extends Command
{
    protected $signature = 'rooms:enforce-windows';

    protected $description = 'Remove students from rooms outside class time and close stale presences';

    private const STALE_HOURS = 12;

    public function handle(RoomControl $control): int
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $schedules = [];
        $rosters = [];

        $presences = RoomPresence::query()->open()->with('room')->get();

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

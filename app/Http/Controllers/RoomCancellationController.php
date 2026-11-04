<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Services\RoomSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RoomCancellationController extends Controller
{
    public function store(Request $request, Room $room): RedirectResponse
    {
        abort_unless($room->isManagedBy($request->user()), 403);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $date = CarbonImmutable::parse($data['date'], config('app.timezone'));
        $this->rejectPast($data['date']);

        $already = $room->cancellations()->whereDate('date', $data['date'])->exists();
        if (! $already) {
            if (! (new RoomSchedule($room))->windowOn($date)) {
                throw ValidationException::withMessages(['date' => 'That date is not a scheduled day for this room.']);
            }
            $room->cancellations()->create(['date' => $data['date']]);
        }

        return back()->with('status', 'Date cancelled.');
    }

    public function destroy(Request $request, Room $room, string $date): RedirectResponse
    {
        abort_unless($room->isManagedBy($request->user()), 403);
        $this->rejectPast($date);
        $room->cancellations()->whereDate('date', $date)->delete();

        return back()->with('status', 'Cancellation removed.');
    }

    /** Cancelling (or restoring) a past day would rewrite attendance already recorded for it. */
    private function rejectPast(string $date): void
    {
        if ($date < CarbonImmutable::now(config('app.timezone'))->toDateString()) {
            throw ValidationException::withMessages(['date' => 'Past dates can no longer be cancelled or restored.']);
        }
    }
}

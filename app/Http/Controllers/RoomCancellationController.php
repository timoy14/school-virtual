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
        $this->authorizeRoom($request, $room);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $date = CarbonImmutable::parse($data['date'], config('app.timezone'));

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
        $this->authorizeRoom($request, $room);
        $room->cancellations()->whereDate('date', $date)->delete();

        return back()->with('status', 'Cancellation removed.');
    }

    private function authorizeRoom(Request $request, Room $room): void
    {
        $user = $request->user();
        abort_unless($user->isPrincipal() || $room->owner_id === $user->id, 403);
    }
}

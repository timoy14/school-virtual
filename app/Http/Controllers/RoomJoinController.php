<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Services\LiveKit\LiveKitNotConfigured;
use App\Services\LiveKit\TokenFactory;
use App\Services\RoomAccess;
use App\Services\RoomSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RoomJoinController extends Controller
{
    public function __construct(private RoomAccess $access, private TokenFactory $tokens) {}

    public function show(Request $request, Room $room): Response|RedirectResponse
    {
        $user = $request->user();
        $now = CarbonImmutable::now(config('app.timezone'));
        $schedule = new RoomSchedule($room);
        $result = $this->access->check($user, $room, $now, $schedule);

        if (! $result->allowed && $result->reason === 'locked') {
            return redirect()->route('rooms.index')->with('status', "This room isn't open yet.");
        }
        // 'full' is surfaced when the page requests a token; the page itself may render.
        abort_if(! $result->allowed && $result->reason !== 'full', 403);

        $window = $schedule->currentWindow($now);

        return Inertia::render('Rooms/Live', ['room' => [
            'id' => $room->id,
            'name' => $room->name,
            'schedule_label' => $schedule->label(),
            'closes_at' => $window ? $window['end']->toIso8601String() : null,
            'is_teacher' => $result->isTeacher,
            'is_observer' => $result->observer,
            'identity' => TokenFactory::identityFor($user),
        ]]);
    }

    public function join(Request $request, Room $room): JsonResponse
    {
        $user = $request->user();
        $now = CarbonImmutable::now(config('app.timezone'));
        $schedule = new RoomSchedule($room);
        $result = $this->access->check($user, $room, $now, $schedule);

        if (! $result->allowed) {
            return response()->json(['reason' => $result->reason], $result->reason === 'full' ? 409 : 403);
        }

        $isTeacher = $result->isTeacher;

        // Students must not be able to connect after their window closes.
        $window = $schedule->currentWindow($now);
        $expiresBy = ! $isTeacher && ! $result->observer && $window ? $window['end'] : null;

        try {
            $token = $this->tokens->make($user, $room, $result->observer, $isTeacher, $expiresBy);
        } catch (LiveKitNotConfigured $e) {
            report($e);

            return response()->json(['reason' => 'not_configured', 'message' => $e->getMessage()], 503);
        }

        return response()->json([
            'token' => $token,
            'url' => config('livekit.url'),
            'identity' => TokenFactory::identityFor($user),
            'observer' => $result->observer,
            'closes_at' => $window ? $window['end']->toIso8601String() : null,
        ]);
    }
}

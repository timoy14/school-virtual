<?php

namespace App\Http\Controllers;

use App\Events\HandChanged;
use App\Http\Controllers\Concerns\ChecksRoomAccess;
use App\Models\Room;
use App\Models\User;
use App\Services\RoomAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class HandController extends Controller
{
    use ChecksRoomAccess;

    public function index(Request $request, Room $room): JsonResponse
    {
        $this->ensureAllowed($request->user(), $room);

        return response()->json($this->hands($room));
    }

    public function raise(Request $request, Room $room): JsonResponse
    {
        $user = $request->user();
        $this->ensureAllowed($user, $room);
        abort_unless(app(RoomAccess::class)->isRosteredStudent($user, $room), 403);

        $hands = $this->mutate($room, function (array $hands) use ($user) {
            if (collect($hands)->contains('user_id', $user->id)) {
                return $hands;
            }
            $hands[] = [
                'user_id' => $user->id,
                'name' => $user->full_name,
                'raised_at' => CarbonImmutable::now()->toIso8601String(),
            ];

            return $hands;
        });

        $this->broadcastSafely(fn () => HandChanged::dispatch($room->id, $hands));

        return response()->json($hands);
    }

    public function lower(Request $request, Room $room, User $user): JsonResponse
    {
        $actor = $request->user();
        $this->ensureAllowed($actor, $room);
        abort_unless($actor->id === $user->id || $this->canModerate($actor, $room), 403);

        $hands = $this->mutate($room, fn (array $hands) => array_values(
            array_filter($hands, fn (array $h) => $h['user_id'] !== $user->id)
        ));

        $this->broadcastSafely(fn () => HandChanged::dispatch($room->id, $hands));

        return response()->json($hands);
    }

    /** @return array<int, array{user_id:int,name:string,raised_at:string}> */
    private function hands(Room $room): array
    {
        return Cache::get("room:{$room->id}:hands", []);
    }

    /**
     * @param  callable(array): array  $change
     * @return array<int, array{user_id:int,name:string,raised_at:string}>
     */
    private function mutate(Room $room, callable $change): array
    {
        try {
            return Cache::lock("room:{$room->id}:hands:lock", 5)->block(2, function () use ($room, $change) {
                $hands = $change($this->hands($room));
                Cache::put("room:{$room->id}:hands", $hands, now()->addHours(12));

                return $hands;
            });
        } catch (LockTimeoutException) {
            abort(response()->json(['reason' => 'busy'], 409));
        }
    }
}

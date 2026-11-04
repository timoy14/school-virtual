<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Models\User;
use App\Services\LiveKit\LiveKitNotConfigured;
use App\Services\LiveKit\ParticipantNotFound;
use App\Services\LiveKit\RoomControl;
use App\Services\RoomAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

class RoomModerationController extends Controller
{
    public function __construct(private RoomAccess $access, private RoomControl $control) {}

    public function mute(Request $request, Room $room, User $user): Response|JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->isPrincipal() || $this->access->isRosteredTeacher($actor, $room), 403);
        abort_unless($room->students()->where('users.id', $user->id)->exists(), 403);

        try {
            $this->control->muteParticipant($room->livekit_name, 'u'.$user->id);
        } catch (LiveKitNotConfigured $e) {
            report($e);

            return response()->json(['reason' => 'not_configured'], 503);
        } catch (ParticipantNotFound) {
            // Student isn't connected: nothing to mute.
        } catch (Throwable $e) {
            report($e);

            return response()->json(['reason' => 'livekit_error'], 502);
        }

        return response()->noContent();
    }
}

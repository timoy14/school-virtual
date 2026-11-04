<?php

namespace App\Http\Controllers;

use App\Events\ChatMessageDeleted;
use App\Events\ChatMessageSent;
use App\Http\Controllers\Concerns\ChecksRoomAccess;
use App\Models\ChatMessage;
use App\Models\Room;
use App\Services\RoomAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatController extends Controller
{
    use ChecksRoomAccess;

    public function index(Request $request, Room $room): JsonResponse
    {
        $this->ensureAllowed($request->user(), $room);

        $teacherIds = $room->teachers()->pluck('users.id')->all();

        $messages = ChatMessage::query()->with('user')->where('room_id', $room->id)
            ->latest('id')->limit(100)->get()->reverse()->values()
            ->map(fn (ChatMessage $m) => $m->toPayload(in_array($m->user_id, $teacherIds, true)));

        return response()->json($messages);
    }

    public function store(Request $request, Room $room): JsonResponse
    {
        $user = $request->user();
        $this->ensureAllowed($user, $room);

        $data = $request->validate(['body' => ['required', 'string', 'max:1000']]);
        $body = trim($data['body']);
        abort_if($body === '', 422, 'Message is empty.');

        $message = ChatMessage::create(['room_id' => $room->id, 'user_id' => $user->id, 'body' => $body]);
        $payload = $message->load('user')->toPayload(app(RoomAccess::class)->isRosteredTeacher($user, $room));

        $this->broadcastSafely(fn () => ChatMessageSent::dispatch($room->id, $payload));

        return response()->json($payload, 201);
    }

    public function destroy(Request $request, Room $room, ChatMessage $message): JsonResponse
    {
        $user = $request->user();
        $this->ensureAllowed($user, $room);
        abort_unless($this->canModerate($user, $room), 403);
        abort_unless($message->room_id === $room->id, 404);

        $message->deleted_by = $user->id;
        $message->save();
        $message->delete();

        $this->broadcastSafely(fn () => ChatMessageDeleted::dispatch($room->id, $message->id));

        return response()->json(['id' => $message->id]);
    }
}

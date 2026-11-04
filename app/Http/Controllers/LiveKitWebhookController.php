<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use App\Services\LiveKit\WebhookVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class LiveKitWebhookController extends Controller
{
    public function __invoke(Request $request, WebhookVerifier $verifier): Response
    {
        try {
            $event = $verifier->verify($request->getContent(), $request->header('Authorization'));
        } catch (\Throwable) {
            return response('Invalid signature', 401);
        }

        $room = $event['room'] ? Room::where('livekit_name', $event['room'])->first() : null;
        if (! $room) {
            return response()->noContent();
        }

        $at = ($event['created_at'] ?? 0) > 0
            ? CarbonImmutable::createFromTimestamp($event['created_at'], config('app.timezone'))
            : CarbonImmutable::now();

        DB::transaction(function () use ($event, $room, $at) {
            match ($event['event']) {
                'participant_joined' => $this->joined($room, $event, $at),
                'participant_left' => $this->left($room, $event['identity'], $at),
                'room_finished' => RoomPresence::where('room_id', $room->id)->open()->update(['left_at' => $at]),
                default => null,
            };
        });

        return response()->noContent();
    }

    private function userId(?string $identity): ?int
    {
        if (! $identity || ! preg_match('/^u(\d+)$/', $identity, $m)) {
            return null;
        }

        return User::whereKey((int) $m[1])->exists() ? (int) $m[1] : null;
    }

    private function joined(Room $room, array $event, CarbonImmutable $at): void
    {
        $userId = $this->userId($event['identity']);
        if (! $userId || RoomPresence::where('room_id', $room->id)->where('user_id', $userId)->open()->exists()) {
            return;
        }

        $meta = json_decode($event['metadata'] ?? '', true);

        RoomPresence::create([
            'room_id' => $room->id,
            'user_id' => $userId,
            'livekit_identity' => $event['identity'],
            'joined_at' => $at,
            'observer' => is_array($meta) && ($meta['observer'] ?? false) === true,
        ]);
    }

    private function left(Room $room, ?string $identity, CarbonImmutable $at): void
    {
        $userId = $this->userId($identity);
        if (! $userId) {
            return;
        }

        RoomPresence::where('room_id', $room->id)->where('user_id', $userId)->open()
            ->latest('joined_at')->latest('id')->first()?->update(['left_at' => $at]);
    }
}

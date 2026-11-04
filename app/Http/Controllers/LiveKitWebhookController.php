<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Models\RoomPresence;
use App\Models\User;
use App\Services\LiveKit\WebhookVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LiveKitWebhookController extends Controller
{
    private const HANDLED = ['participant_joined', 'participant_left', 'room_finished'];

    public function __invoke(Request $request, WebhookVerifier $verifier): Response
    {
        try {
            $event = $verifier->verify($request->getContent(), $request->header('Authorization'));
        } catch (\Throwable $e) {
            Log::warning('LiveKit webhook rejected: '.$e->getMessage());

            return response('Invalid signature', 401);
        }

        if (! in_array($event['event'], self::HANDLED, true)) {
            return response()->noContent();
        }

        $room = $event['room'] ? Room::where('livekit_name', $event['room'])->first() : null;
        if (! $room) {
            return response()->noContent();
        }

        $at = ($event['created_at'] ?? 0) > 0
            ? CarbonImmutable::createFromTimestamp($event['created_at'], config('app.timezone'))
            : CarbonImmutable::now();

        $id = $event['id'] ?? '';
        $seenKey = "livekit:webhook:{$id}";
        if ($id !== '' && ! Cache::add($seenKey, true, now()->addDay())) {
            return response()->noContent();
        }

        try {
            $this->handle($event, $room, $at);
        } catch (\Throwable $e) {
            // Allow LiveKit's retry to be processed.
            if ($id !== '') {
                Cache::forget($seenKey);
            }

            throw $e;
        }

        return response()->noContent();
    }

    private function handle(array $event, Room $room, CarbonImmutable $at): void
    {
        DB::transaction(function () use ($event, $room, $at) {
            Room::whereKey($room->id)->lockForUpdate()->first();

            match ($event['event']) {
                'participant_joined' => $this->joined($room, $event, $at),
                'participant_left' => $this->left($room, $event, $at),
                'room_finished' => RoomPresence::where('room_id', $room->id)->open()->where('joined_at', '<=', $at)->update(['left_at' => $at]),
                default => null,
            };
        });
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
        if (! $userId) {
            return;
        }

        $sid = ($event['sid'] ?? null) ?: null;
        $mine = RoomPresence::where('room_id', $room->id)->where('user_id', $userId);

        if ($sid) {
            // One row per LiveKit session: a replayed or post-leave join for this SID is stale.
            // Other sessions of the same identity (reconnect, second tab) never block it.
            if ((clone $mine)->where('livekit_sid', $sid)->exists() || Cache::has($this->leftKey($room, "sid:{$sid}"))) {
                return;
            }
        } else {
            $tombstone = Cache::get($this->leftKey($room, "u{$userId}"));
            $stale = (clone $mine)
                ->where(fn ($q) => $q->whereNull('left_at')->orWhere('left_at', '>=', $at)->orWhere('joined_at', '>=', $at))
                ->exists();
            if ($stale || ($tombstone !== null && $tombstone >= $at->getTimestamp())) {
                return;
            }
        }

        $meta = json_decode($event['metadata'] ?? '', true);

        RoomPresence::create([
            'room_id' => $room->id,
            'user_id' => $userId,
            'livekit_identity' => $event['identity'],
            'livekit_sid' => $sid,
            'joined_at' => $at,
            'observer' => is_array($meta) && ($meta['observer'] ?? false) === true,
        ]);
    }

    private function left(Room $room, array $event, CarbonImmutable $at): void
    {
        $userId = $this->userId($event['identity']);
        if (! $userId) {
            return;
        }

        $sid = ($event['sid'] ?? null) ?: null;
        $open = fn () => RoomPresence::where('room_id', $room->id)->where('user_id', $userId)->open();

        // Remember the leave so a delayed, out-of-order join cannot open a stale row.
        $key = $this->leftKey($room, $sid ? "sid:{$sid}" : "u{$userId}");
        Cache::put($key, max((int) Cache::get($key, 0), $at->getTimestamp()), now()->addDay());

        $row = $sid ? $open()->where('livekit_sid', $sid)->first() : null;
        // Rows without a SID (opened before SIDs were tracked) fall back to identity matching.
        $row ??= $open()->when($sid, fn ($q) => $q->whereNull('livekit_sid'))
            ->where('joined_at', '<=', $at)
            ->latest('joined_at')->latest('id')->first();

        $row?->update(['left_at' => max($at, CarbonImmutable::instance($row->joined_at))]);
    }

    private function leftKey(Room $room, string $session): string
    {
        return RoomPresence::leftCacheKey($room->id, $session);
    }
}

<?php

namespace App\Services\LiveKit;

use Agence104\LiveKit\AccessToken;
use Agence104\LiveKit\AccessTokenOptions;
use Agence104\LiveKit\VideoGrant;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;

class TokenFactory
{
    public const TTL_SECONDS = 600;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $apiSecret,
    ) {}

    public static function identityFor(User $user): string
    {
        return "u{$user->id}";
    }

    /**
     * @param  CarbonImmutable|null  $expiresBy  hard upper bound for the token's lifetime (e.g. the student's window end)
     *
     * @throws LiveKitNotConfigured
     */
    public function make(User $user, Room $room, bool $observer, bool $isTeacher, ?CarbonImmutable $expiresBy = null): string
    {
        if ($this->apiKey === '' || strlen($this->apiSecret) < 32) {
            throw new LiveKitNotConfigured('LiveKit is not configured: LIVEKIT_API_SECRET must be at least 32 characters.');
        }

        $ttl = self::TTL_SECONDS;
        if ($expiresBy !== null) {
            $ttl = max(1, min($ttl, $expiresBy->getTimestamp() - CarbonImmutable::now()->getTimestamp()));
        }

        $options = (new AccessTokenOptions)
            ->setIdentity(self::identityFor($user))
            ->setName($user->full_name)
            ->setTtl($ttl)
            ->setMetadata(json_encode([
                'role' => $user->role->value,
                'observer' => $observer,
                'is_teacher' => $isTeacher,
                'user_id' => $user->id,
            ]));

        $sources = $isTeacher
            ? ['camera', 'microphone', 'screen_share', 'screen_share_audio']
            : ['camera', 'microphone'];

        $grant = (new VideoGrant)
            ->setRoomJoin()
            ->setRoomName($room->livekit_name)
            ->setCanSubscribe()
            ->setCanPublish(! $observer)
            ->setCanPublishSources($observer ? [] : $sources)
            ->setCanPublishData()
            ->setCanUpdateOwnMetadata(false);

        return (new AccessToken($this->apiKey, $this->apiSecret, $options))
            ->setGrant($grant)
            ->toJwt();
    }
}

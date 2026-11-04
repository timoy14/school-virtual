<?php

namespace App\Services\LiveKit;

use Agence104\LiveKit\AccessToken;
use Agence104\LiveKit\AccessTokenOptions;
use Agence104\LiveKit\VideoGrant;
use App\Models\Room;
use App\Models\User;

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

    public function make(User $user, Room $room, bool $observer, bool $isTeacher): string
    {
        $options = (new AccessTokenOptions)
            ->setIdentity(self::identityFor($user))
            ->setName($user->full_name)
            ->setTtl(self::TTL_SECONDS)
            ->setMetadata(json_encode([
                'role' => $user->role->value,
                'observer' => $observer,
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

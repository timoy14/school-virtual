<?php

namespace App\Services\LiveKit;

use Agence104\LiveKit\RoomServiceClient;
use Livekit\TrackSource;

class SdkRoomControl implements RoomControl
{
    public function __construct(private string $url, private string $apiKey, private string $apiSecret) {}

    public function removeParticipant(string $room, string $identity): void
    {
        $this->client()->removeParticipant($room, $identity);
    }

    public function muteParticipant(string $room, string $identity): void
    {
        $client = $this->client();
        $participant = $client->getParticipant($room, $identity);

        foreach ($participant->getTracks() as $track) {
            if ($track->getSource() === TrackSource::MICROPHONE && ! $track->getMuted()) {
                $client->mutePublishedTrack($room, $identity, $track->getSid(), true);
            }
        }
    }

    private function client(): RoomServiceClient
    {
        if ($this->url === '' || $this->apiKey === '' || $this->apiSecret === '') {
            throw new LiveKitNotConfigured('LiveKit is not configured.');
        }

        // The server API speaks HTTP(S); the configured client URL is ws(s)://.
        $host = preg_replace('#^ws(s?)://#', 'http$1://', $this->url);

        return new RoomServiceClient($host, $this->apiKey, $this->apiSecret);
    }
}

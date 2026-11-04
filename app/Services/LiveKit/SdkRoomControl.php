<?php

namespace App\Services\LiveKit;

use Agence104\LiveKit\RoomServiceClient;
use Livekit\TrackSource;
use Throwable;
use Twirp\Error as TwirpError;

class SdkRoomControl implements RoomControl
{
    public function __construct(private string $url, private string $apiKey, private string $apiSecret) {}

    public function removeParticipant(string $room, string $identity): void
    {
        $client = $this->client();

        try {
            $client->removeParticipant($room, $identity);
        } catch (Throwable $e) {
            throw $this->translate($e);
        }
    }

    public function muteParticipant(string $room, string $identity): void
    {
        $client = $this->client();

        try {
            $participant = $client->getParticipant($room, $identity);

            foreach ($participant->getTracks() as $track) {
                if ($track->getSource() === TrackSource::MICROPHONE && ! $track->getMuted()) {
                    $client->mutePublishedTrack($room, $identity, $track->getSid(), true);
                }
            }
        } catch (Throwable $e) {
            throw $this->translate($e);
        }
    }

    public function listParticipants(string $room): array
    {
        $client = $this->client();

        try {
            $participants = $client->listParticipants($room)->getParticipants();
        } catch (TwirpError $e) {
            // A room LiveKit doesn't know has nobody in it; anything else is a real failure.
            if ($e->getErrorCode() === 'not_found') {
                return [];
            }

            throw $e;
        }

        $list = [];
        foreach ($participants as $p) {
            $list[] = [
                'identity' => $p->getIdentity(),
                'sid' => $p->getSid(),
                'joined_at' => (int) $p->getJoinedAt(),
                'metadata' => $p->getMetadata() ?: null,
            ];
        }

        return $list;
    }

    /** Twirp not_found (participant/room absent) becomes ParticipantNotFound; anything else is passed through. */
    private function translate(Throwable $e): Throwable
    {
        return $e instanceof TwirpError && $e->getErrorCode() === 'not_found'
            ? new ParticipantNotFound($e->getMessage(), 0, $e)
            : $e;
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

<?php

namespace App\Services\LiveKit;

use Agence104\LiveKit\WebhookReceiver;

class SdkWebhookVerifier implements WebhookVerifier
{
    public function __construct(private string $apiKey, private string $apiSecret) {}

    public function verify(string $body, ?string $auth): array
    {
        $event = (new WebhookReceiver($this->apiKey, $this->apiSecret))->receive($body, $auth);
        $participant = $event->getParticipant();

        return [
            'id' => (string) $event->getId(),
            'event' => $event->getEvent(),
            'room' => $event->getRoom()?->getName() ?: null,
            'identity' => $participant?->getIdentity() ?: null,
            'sid' => $participant?->getSid() ?: null,
            'metadata' => $participant?->getMetadata() ?: null,
            'created_at' => (int) $event->getCreatedAt(),
        ];
    }
}

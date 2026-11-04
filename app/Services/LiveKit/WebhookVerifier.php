<?php

namespace App\Services\LiveKit;

interface WebhookVerifier
{
    /**
     * Verify the request signature and normalize the event.
     *
     * @return array{id: string, event: string, room: ?string, identity: ?string, sid: ?string, metadata: ?string, created_at: int}
     *
     * @throws \Throwable when the signature or body is invalid
     */
    public function verify(string $body, ?string $auth): array;
}

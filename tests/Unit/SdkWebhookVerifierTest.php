<?php

use Agence104\LiveKit\AccessToken;
use Agence104\LiveKit\VideoGrant;
use App\Services\LiveKit\SdkWebhookVerifier;

function signedWebhook(string $body, string $secret = 'secret-secret-secret-secret-1234'): string
{
    return (new AccessToken('key', $secret))
        ->setGrant(new VideoGrant)
        ->setSha256(base64_encode(hash('sha256', $body, true)))
        ->toJwt();
}

$body = json_encode(['event' => 'participant_joined', 'room' => ['name' => 'r1'],
    'participant' => ['sid' => 'PA_7', 'identity' => 'u7', 'metadata' => '{"observer":true}'], 'createdAt' => 1793000000]);

it('verifies a real signed request and normalizes it', function () use ($body) {
    $v = new SdkWebhookVerifier('key', 'secret-secret-secret-secret-1234');
    expect($v->verify($body, signedWebhook($body)))->toBe([
        'id' => '', 'event' => 'participant_joined', 'room' => 'r1', 'identity' => 'u7', 'sid' => 'PA_7',
        'metadata' => '{"observer":true}', 'created_at' => 1793000000,
    ]);
});

it('rejects a tampered body, wrong secret, and missing header', function () use ($body) {
    $v = new SdkWebhookVerifier('key', 'secret-secret-secret-secret-1234');
    expect(fn () => $v->verify($body.' ', signedWebhook($body)))->toThrow(Exception::class)
        ->and(fn () => $v->verify($body, signedWebhook($body, 'other-other-other-other-other-12')))->toThrow(Exception::class)
        ->and(fn () => $v->verify($body, null))->toThrow(Exception::class);
});

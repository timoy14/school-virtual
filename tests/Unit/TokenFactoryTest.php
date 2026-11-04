<?php

use App\Enums\Role;
use App\Models\Room;
use App\Models\User;
use App\Services\LiveKit\LiveKitNotConfigured;
use App\Services\LiveKit\TokenFactory;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Tests\TestCase;

uses(TestCase::class);

function decodeToken(string $jwt): object
{
    return JWT::decode($jwt, new Key(config('livekit.api_secret'), 'HS256'));
}

function tokenRoom(): Room
{
    $r = new Room;
    $r->livekit_name = 'room-abc';

    return $r;
}

function tokenUser(string $role): User
{
    $u = new User(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $u->id = 42;
    $u->role = Role::from($role);

    return $u;
}

it('builds a student token without screen share', function () {
    $t = decodeToken(app(TokenFactory::class)->make(tokenUser('student'), tokenRoom(), false, false));

    expect($t->iss)->toBe('testkey')
        ->and($t->sub)->toBe('u42')
        ->and($t->name)->toBe('Ana Cruz')
        ->and(json_decode($t->metadata, true))->toBe(['role' => 'student', 'observer' => false, 'is_teacher' => false, 'user_id' => 42])
        ->and($t->exp - $t->nbf)->toBe(600)
        ->and($t->video->roomJoin)->toBeTrue()
        ->and($t->video->room)->toBe('room-abc')
        ->and($t->video->canSubscribe)->toBeTrue()
        ->and($t->video->canPublish)->toBeTrue()
        ->and($t->video->canPublishData)->toBeTrue()
        ->and($t->video->canUpdateOwnMetadata)->toBeFalse()
        ->and($t->video->canPublishSources)->toBe(['camera', 'microphone']);
});

it('lets teachers screen share', function () {
    $t = decodeToken(app(TokenFactory::class)->make(tokenUser('teacher'), tokenRoom(), false, true));

    expect($t->video->canPublishSources)->toBe(['camera', 'microphone', 'screen_share', 'screen_share_audio']);
});

it('makes observers unable to publish', function () {
    $t = decodeToken(app(TokenFactory::class)->make(tokenUser('principal'), tokenRoom(), true, false));

    expect($t->video->canPublish)->toBeFalse()
        ->and($t->video->canPublishSources)->toBe([])
        ->and(json_decode($t->metadata, true)['observer'])->toBeTrue();
});

it('reads credentials from config at resolve time', function () {
    config(['livekit.api_key' => 'otherkey']);

    $t = decodeToken(app(TokenFactory::class)->make(tokenUser('student'), tokenRoom(), false, false));

    expect($t->iss)->toBe('otherkey');
});

it('marks teachers in metadata', function () {
    $t = decodeToken(app(TokenFactory::class)->make(tokenUser('teacher'), tokenRoom(), false, true));

    expect(json_decode($t->metadata, true)['is_teacher'])->toBeTrue();
});

it('caps ttl at expiresBy but never below 1s or above 600s', function () {
    $f = app(TokenFactory::class);
    $ttl = fn ($by) => ($t = decodeToken($f->make(tokenUser('student'), tokenRoom(), false, false, $by)))->exp - $t->nbf;

    expect($ttl(CarbonImmutable::now()->addSeconds(10)))->toBeBetween(9, 10)
        ->and($ttl(CarbonImmutable::now()->subMinute()))->toBe(1)
        ->and($ttl(CarbonImmutable::now()->addHour()))->toBe(600);
});

it('rejects a short secret with a clear error', function () {
    config(['livekit.api_secret' => 'short']);

    app(TokenFactory::class)->make(tokenUser('student'), tokenRoom(), false, false);
})->throws(LiveKitNotConfigured::class, 'at least 32 characters');

<?php

use App\Models\User;
use App\Services\LiveKit\ParticipantNotFound;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lets a room teacher mute their student', function () {
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);

    $this->actingAs($t)->postJson("/rooms/{$room->id}/participants/{$s->id}/mute")->assertNoContent();

    expect($fake->muted)->toBe([[$room->livekit_name, "u{$s->id}"]]);
});

it('lets the principal mute', function () {
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);

    $this->actingAs(User::factory()->principal()->create())
        ->postJson("/rooms/{$room->id}/participants/{$s->id}/mute")->assertNoContent();

    expect($fake->muted)->toHaveCount(1);
});

it('forbids students from muting', function () {
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    [$a, $b] = User::factory()->student()->count(2)->create();
    $room = enforceRoom($t, [$a, $b]);

    $this->actingAs($a)->postJson("/rooms/{$room->id}/participants/{$b->id}/mute")->assertForbidden();

    expect($fake->muted)->toBe([]);
});

it('forbids a teacher from muting another room\'s student', function () {
    $fake = fakeControl();
    $t = User::factory()->teacher()->create();
    $other = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t);
    enforceRoom($other, [$s]);

    $this->actingAs($t)->postJson("/rooms/{$room->id}/participants/{$s->id}/mute")->assertForbidden();
    $this->actingAs($other)->postJson("/rooms/{$room->id}/participants/{$s->id}/mute")->assertForbidden();

    expect($fake->muted)->toBe([]);
});

it('forbids muting a teacher', function () {
    fakeControl();
    $t = User::factory()->teacher()->create();
    $room = enforceRoom($t);

    $this->actingAs($t)->postJson("/rooms/{$room->id}/participants/{$t->id}/mute")->assertForbidden();
});

it('returns 204 when the student is not connected', function () {
    $fake = fakeControl();
    $fake->muteError = new ParticipantNotFound('gone');
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);

    $this->actingAs($t)->postJson("/rooms/{$room->id}/participants/{$s->id}/mute")->assertNoContent();
});

it('surfaces other LiveKit failures as 502', function () {
    $fake = fakeControl();
    $fake->muteError = new RuntimeException('boom');
    $t = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $room = enforceRoom($t, [$s]);

    $this->actingAs($t)->postJson("/rooms/{$room->id}/participants/{$s->id}/mute")
        ->assertStatus(502)->assertJsonPath('reason', 'livekit_error');
});

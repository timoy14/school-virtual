<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__.'/EnforceRoomWindowsTest.php';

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

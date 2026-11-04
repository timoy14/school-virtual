<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    app('Illuminate\Broadcasting\BroadcastManager')->purge('reverb');
    // Channel callbacks register on the active driver, so re-register them on the reverb one.
    require base_path('routes/channels.php');

    $this->teacher = User::factory()->teacher()->create();
    $this->student = User::factory()->student()->create();
    $this->room = enforceRoom($this->teacher, [$this->student]);
});

function authChannel(object $test, User $user, int $roomId)
{
    return $test->actingAs($user)->post('/broadcasting/auth', [
        'channel_name' => "private-room.{$roomId}",
        'socket_id' => '1234.5678',
    ]);
}

it('authorizes a rostered teacher', function () {
    authChannel($this, $this->teacher, $this->room->id)->assertOk()->assertJsonStructure(['auth']);
});

it('denies an unrostered user', function () {
    authChannel($this, User::factory()->student()->create(), $this->room->id)->assertForbidden();
    authChannel($this, User::factory()->teacher()->create(), $this->room->id)->assertForbidden();
});

it('denies a rostered student outside the window and allows inside', function () {
    $this->travelTo('2026-11-04 10:00:00');
    authChannel($this, $this->student, $this->room->id)->assertForbidden();
    $this->travelTo('2026-11-04 08:30:00');
    authChannel($this, $this->student, $this->room->id)->assertOk();
});

it('allows the principal observer', function () {
    authChannel($this, User::factory()->principal()->create(), $this->room->id)->assertOk();
});

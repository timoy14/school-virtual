<?php

use App\Events\HandChanged;
use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->teacher = User::factory()->teacher()->create();
    [$this->a, $this->b] = User::factory()->student()->count(2)->create();
    $this->outsider = User::factory()->student()->create();
    $this->room = enforceRoom($this->teacher, [$this->a, $this->b]);
    $this->travelTo('2026-11-04 08:30:00');
});

it('keeps raise order, does not duplicate, and broadcasts the full list', function () {
    Event::fake([HandChanged::class]);

    $this->actingAs($this->a)->postJson("/rooms/{$this->room->id}/hand")->assertOk();
    $this->actingAs($this->b)->postJson("/rooms/{$this->room->id}/hand")->assertOk();
    $this->actingAs($this->a)->postJson("/rooms/{$this->room->id}/hand")->assertOk();

    $res = $this->actingAs($this->teacher)->getJson("/rooms/{$this->room->id}/hands")->assertOk();
    expect(collect($res->json())->pluck('user_id')->all())->toBe([$this->a->id, $this->b->id])
        ->and(array_keys($res->json('0')))->toBe(['user_id', 'name', 'raised_at']);

    Event::assertDispatched(HandChanged::class, fn ($e) => $e->broadcastAs() === 'hand.changed'
        && count($e->hands) === 2 && $e->roomId === $this->room->id);
    expect(Cache::get("room:{$this->room->id}:hands"))->toHaveCount(2);
});

it('only lets rostered students raise a hand', function () {
    $this->actingAs($this->teacher)->postJson("/rooms/{$this->room->id}/hand")->assertForbidden();
    $this->actingAs(User::factory()->principal()->create())->postJson("/rooms/{$this->room->id}/hand")->assertForbidden();
    $this->actingAs($this->outsider)->postJson("/rooms/{$this->room->id}/hand")->assertForbidden();
    $this->travelTo('2026-11-04 10:00:00');
    $this->actingAs($this->a)->postJson("/rooms/{$this->room->id}/hand")->assertForbidden();
});

it('lets a student lower their own hand but not another', function () {
    $this->actingAs($this->a)->postJson("/rooms/{$this->room->id}/hand");
    $this->actingAs($this->b)->postJson("/rooms/{$this->room->id}/hand");

    $this->actingAs($this->b)->deleteJson("/rooms/{$this->room->id}/hand/{$this->a->id}")->assertForbidden();
    $this->actingAs($this->a)->deleteJson("/rooms/{$this->room->id}/hand/{$this->a->id}")->assertOk();

    expect(collect(Cache::get("room:{$this->room->id}:hands"))->pluck('user_id')->all())->toBe([$this->b->id]);
});

it('lets a teacher or principal lower anyone', function () {
    $this->actingAs($this->a)->postJson("/rooms/{$this->room->id}/hand");
    $this->actingAs($this->b)->postJson("/rooms/{$this->room->id}/hand");

    $this->actingAs($this->teacher)->deleteJson("/rooms/{$this->room->id}/hand/{$this->a->id}")->assertOk();
    $this->actingAs(User::factory()->principal()->create())
        ->deleteJson("/rooms/{$this->room->id}/hand/{$this->b->id}")->assertOk()->assertExactJson([]);
});

it('hides hands from non-members', function () {
    $this->actingAs($this->outsider)->getJson("/rooms/{$this->room->id}/hands")->assertForbidden();
});

it('still returns 200 and keeps the hand when broadcasting fails', function () {
    useThrowingBroadcaster();

    $this->actingAs($this->a)->postJson("/rooms/{$this->room->id}/hand")->assertOk();
    expect(Cache::get("room:{$this->room->id}:hands"))->toHaveCount(1);
});

it('throttles hand raises at 30 per minute', function () {
    $this->actingAs($this->a);
    foreach (range(1, 30) as $i) {
        $this->postJson("/rooms/{$this->room->id}/hand")->assertOk();
    }
    $this->postJson("/rooms/{$this->room->id}/hand")->assertStatus(429);
});

it('returns 409 busy when the hands lock cannot be acquired', function () {
    // Carbon is frozen by travelTo, so a real lock wait would never time out; simulate the timeout.
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::partialMock()->shouldReceive('lock')->andReturn($lock);

    $this->actingAs($this->a)->postJson("/rooms/{$this->room->id}/hand")
        ->assertStatus(409)->assertJson(['reason' => 'busy']);
});

<?php

use App\Events\ChatMessageDeleted;
use App\Events\ChatMessageSent;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->teacher = User::factory()->teacher()->create();
    $this->student = User::factory()->student()->create();
    $this->other = User::factory()->student()->create();
    $this->room = enforceRoom($this->teacher, [$this->student]); // Wednesdays 08:00-09:00
    $this->travelTo('2026-11-04 08:30:00');
});

it('lets a rostered student post, trims, and broadcasts', function () {
    Event::fake([ChatMessageSent::class]);

    $this->actingAs($this->student)->postJson("/rooms/{$this->room->id}/messages", ['body' => '  hello  '])
        ->assertCreated()
        ->assertJsonPath('body', 'hello')
        ->assertJsonPath('is_teacher', false)
        ->assertJsonPath('user_id', $this->student->id);

    Event::assertDispatched(ChatMessageSent::class, fn ($e) => $e->roomId === $this->room->id
        && $e->broadcastAs() === 'chat.sent' && $e->message['body'] === 'hello');
});

it('validates the body', function () {
    $this->actingAs($this->student);
    $this->postJson("/rooms/{$this->room->id}/messages", ['body' => '   '])->assertStatus(422);
    $this->postJson("/rooms/{$this->room->id}/messages", ['body' => str_repeat('a', 1001)])->assertStatus(422);
});

it('forbids posting when the room is locked or the user is not rostered', function () {
    Event::fake([ChatMessageSent::class]);
    $this->travelTo('2026-11-04 10:00:00');
    $this->actingAs($this->student)->postJson("/rooms/{$this->room->id}/messages", ['body' => 'x'])->assertForbidden();
    $this->travelTo('2026-11-04 08:30:00');
    $this->actingAs($this->other)->postJson("/rooms/{$this->room->id}/messages", ['body' => 'x'])->assertForbidden();
    $this->actingAs($this->other)->getJson("/rooms/{$this->room->id}/messages")->assertForbidden();
    Event::assertNotDispatched(ChatMessageSent::class);
});

it('flags teacher messages and lets the principal post without being a teacher', function () {
    $principal = User::factory()->principal()->create();
    $this->actingAs($this->teacher)->postJson("/rooms/{$this->room->id}/messages", ['body' => 'hi'])
        ->assertCreated()->assertJsonPath('is_teacher', true);
    $this->actingAs($principal)->postJson("/rooms/{$this->room->id}/messages", ['body' => 'hello'])
        ->assertCreated()->assertJsonPath('is_teacher', false)->assertJsonPath('name', $principal->full_name);
});

it('lists the last 100 non-deleted messages oldest first', function () {
    foreach (range(1, 102) as $i) {
        ChatMessage::create(['room_id' => $this->room->id, 'user_id' => $this->student->id, 'body' => "m{$i}"]);
    }
    ChatMessage::where('body', 'm102')->first()->delete();

    $res = $this->actingAs($this->student)->getJson("/rooms/{$this->room->id}/messages")->assertOk();
    expect($res->json())->toHaveCount(100)
        ->and($res->json('0.body'))->toBe('m2')
        ->and($res->json('99.body'))->toBe('m101')
        ->and(array_keys($res->json('0')))->toBe(['id', 'user_id', 'name', 'is_teacher', 'body', 'created_at']);
});

it('lets a teacher or principal soft delete and broadcasts', function () {
    Event::fake([ChatMessageDeleted::class]);
    $msg = ChatMessage::create(['room_id' => $this->room->id, 'user_id' => $this->student->id, 'body' => 'x']);

    $this->actingAs($this->teacher)->deleteJson("/rooms/{$this->room->id}/messages/{$msg->id}")->assertOk();

    $msg->refresh();
    expect($msg->trashed())->toBeTrue()->and($msg->deleted_by)->toBe($this->teacher->id);
    Event::assertDispatched(ChatMessageDeleted::class, fn ($e) => $e->id === $msg->id && $e->broadcastAs() === 'chat.deleted');

    $msg2 = ChatMessage::create(['room_id' => $this->room->id, 'user_id' => $this->student->id, 'body' => 'y']);
    $this->actingAs(User::factory()->principal()->create())
        ->deleteJson("/rooms/{$this->room->id}/messages/{$msg2->id}")->assertOk();
});

it('forbids students deleting messages and teachers outside the roster', function () {
    Event::fake([ChatMessageDeleted::class]);
    $msg = ChatMessage::create(['room_id' => $this->room->id, 'user_id' => $this->other->id, 'body' => 'x']);

    $this->actingAs($this->student)->deleteJson("/rooms/{$this->room->id}/messages/{$msg->id}")->assertForbidden();
    $this->actingAs(User::factory()->teacher()->create())
        ->deleteJson("/rooms/{$this->room->id}/messages/{$msg->id}")->assertForbidden();

    expect($msg->fresh()->trashed())->toBeFalse();
    Event::assertNotDispatched(ChatMessageDeleted::class);
});

it('does not delete a message belonging to another room', function () {
    $room2 = enforceRoom($this->teacher);
    $msg = ChatMessage::create(['room_id' => $room2->id, 'user_id' => $this->teacher->id, 'body' => 'x']);
    $this->actingAs($this->teacher)->deleteJson("/rooms/{$this->room->id}/messages/{$msg->id}")->assertNotFound();
});

it('still returns 201 and persists when broadcasting fails', function () {
    useThrowingBroadcaster();

    $this->actingAs($this->student)->postJson("/rooms/{$this->room->id}/messages", ['body' => 'hi'])->assertCreated();
    expect(ChatMessage::count())->toBe(1);
});

it('throttles message posts at 30 per minute', function () {
    $this->actingAs($this->student);
    foreach (range(1, 30) as $i) {
        $this->postJson("/rooms/{$this->room->id}/messages", ['body' => "m{$i}"])->assertCreated();
    }
    $this->postJson("/rooms/{$this->room->id}/messages", ['body' => 'm31'])->assertStatus(429);
});

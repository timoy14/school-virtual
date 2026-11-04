<?php

use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-11-02 07:00:00'));

function cancelRoom(User $owner): Room
{
    return Room::forceCreate([
        'name' => 'Math', 'owner_id' => $owner->id, 'weekdays' => [1, 3, 5],
        'start_time' => '08:00:00', 'end_time' => '09:00:00',
        'starts_on' => '2026-11-02', 'ends_on' => '2026-11-30', 'livekit_name' => 'room-c',
    ]);
}

it('lets the owner cancel a scheduled date, idempotently', function () {
    $t = User::factory()->teacher()->create();
    $room = cancelRoom($t);

    $this->actingAs($t)->post("/rooms/{$room->id}/cancellations", ['date' => '2026-11-04'])->assertRedirect();
    $this->actingAs($t)->post("/rooms/{$room->id}/cancellations", ['date' => '2026-11-04'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($room->cancellations()->count())->toBe(1);
});

it('rejects a date that is not scheduled', function () {
    $t = User::factory()->teacher()->create();
    $room = cancelRoom($t);

    $this->actingAs($t)->post("/rooms/{$room->id}/cancellations", ['date' => '2026-11-03'])
        ->assertSessionHasErrors('date');
    expect($room->cancellations()->count())->toBe(0);
});

it('lets the owner undo and the principal cancel', function () {
    $t = User::factory()->teacher()->create();
    $p = User::factory()->principal()->create();
    $room = cancelRoom($t);

    $this->actingAs($p)->post("/rooms/{$room->id}/cancellations", ['date' => '2026-11-06'])->assertRedirect();
    expect($room->cancellations()->count())->toBe(1);

    $this->actingAs($t)->delete("/rooms/{$room->id}/cancellations/2026-11-06")->assertRedirect();
    expect($room->cancellations()->count())->toBe(0);
});

it('forbids other teachers', function () {
    $t = User::factory()->teacher()->create();
    $other = User::factory()->teacher()->create();
    $room = cancelRoom($t);

    $this->actingAs($other)->post("/rooms/{$room->id}/cancellations", ['date' => '2026-11-04'])->assertForbidden();
    $this->actingAs($other)->delete("/rooms/{$room->id}/cancellations/2026-11-04")->assertForbidden();
});

it('rejects cancelling or un-cancelling a date before today', function () {
    $this->travelTo('2026-11-05 07:00:00');
    $t = User::factory()->teacher()->create();
    $room = cancelRoom($t);
    $room->cancellations()->create(['date' => '2026-11-02']);

    $this->actingAs($t)->post("/rooms/{$room->id}/cancellations", ['date' => '2026-11-04'])
        ->assertSessionHasErrors('date');
    $this->actingAs($t)->delete("/rooms/{$room->id}/cancellations/2026-11-02")->assertSessionHasErrors('date');
    $this->actingAs($t)->post("/rooms/{$room->id}/cancellations", ['date' => '2026-11-06'])->assertSessionHasNoErrors();

    expect($room->cancellations()->pluck('date')->map->toDateString()->all())->toBe(['2026-11-02', '2026-11-06']);
});

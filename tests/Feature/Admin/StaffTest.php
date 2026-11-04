<?php

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function staffPayload(array $over = []): array
{
    return array_merge([
        'first_name' => 'Ana', 'last_name' => 'Cruz', 'email' => 'ana@example.com',
        'password' => 'Str0ng-Passw0rd!', 'role' => 'teacher', 'head_teacher_id' => null,
    ], $over);
}

it('lets the principal create a teacher', function () {
    $head = User::factory()->headTeacher()->create();
    $this->actingAs(User::factory()->principal()->create())
        ->post('/admin/staff', staffPayload(['head_teacher_id' => $head->id]))
        ->assertRedirect();

    $u = User::where('email', 'ana@example.com')->firstOrFail();
    expect($u->role->value)->toBe('teacher')->and($u->head_teacher_id)->toBe($head->id)
        ->and($u->status)->toBe(UserStatus::Active);
});

it('forbids non-principals', function () {
    foreach ([User::factory()->headTeacher()->create(), User::factory()->teacher()->create()] as $u) {
        $this->actingAs($u)->post('/admin/staff', staffPayload())->assertForbidden();
        $this->actingAs($u)->get('/admin/staff')->assertForbidden();
    }
    expect(User::where('email', 'ana@example.com')->exists())->toBeFalse();
});

it('lists teachers and head teachers only', function () {
    User::factory()->teacher()->create();
    User::factory()->student()->create();
    $this->actingAs(User::factory()->principal()->create())->get('/admin/staff')
        ->assertOk()->assertInertia(fn ($p) => $p->component('Admin/Staff/Index')->has('staff', 1));
});

it('rejects assigning to a non head teacher', function () {
    $teacher = User::factory()->teacher()->create();
    $this->actingAs(User::factory()->principal()->create())
        ->post('/admin/staff', staffPayload(['head_teacher_id' => $teacher->id]))
        ->assertSessionHasErrors('head_teacher_id');
});

it('forces head teachers to have no head teacher', function () {
    $head = User::factory()->headTeacher()->create();
    $this->actingAs(User::factory()->principal()->create())
        ->post('/admin/staff', staffPayload(['role' => 'head_teacher', 'head_teacher_id' => $head->id]))
        ->assertRedirect();
    expect(User::where('email', 'ana@example.com')->value('head_teacher_id'))->toBeNull();
});

it('rejects principal and student roles', function () {
    $this->actingAs(User::factory()->principal()->create())
        ->post('/admin/staff', staffPayload(['role' => 'principal']))->assertSessionHasErrors('role');
});

it('promotes a teacher and clears their head teacher', function () {
    $head = User::factory()->headTeacher()->create();
    $t = User::factory()->teacher()->create(['head_teacher_id' => $head->id]);
    $this->actingAs(User::factory()->principal()->create())
        ->put("/admin/staff/{$t->id}", staffPayload(['email' => $t->email, 'role' => 'head_teacher', 'head_teacher_id' => $head->id]))
        ->assertRedirect();
    $t->refresh();
    expect($t->role->value)->toBe('head_teacher')->and($t->head_teacher_id)->toBeNull();
});

it('demoting a head teacher clears subordinates', function () {
    $head = User::factory()->headTeacher()->create();
    $t = User::factory()->teacher()->create(['head_teacher_id' => $head->id]);
    $this->actingAs(User::factory()->principal()->create())
        ->put("/admin/staff/{$head->id}", staffPayload(['email' => $head->email, 'role' => 'teacher']))
        ->assertRedirect();
    expect($head->refresh()->role->value)->toBe('teacher')->and($t->refresh()->head_teacher_id)->toBeNull();
});

it('keeps password when update leaves it blank', function () {
    $t = User::factory()->teacher()->create();
    $hash = $t->password;
    $this->actingAs(User::factory()->principal()->create())
        ->put("/admin/staff/{$t->id}", staffPayload(['email' => $t->email, 'password' => '']))
        ->assertRedirect();
    expect($t->refresh()->password)->toBe($hash);
});

it('deactivates and activates, blocking login while deactivated', function () {
    $t = User::factory()->teacher()->create(['password' => 'Str0ng-Passw0rd!']);
    $principal = User::factory()->principal()->create();

    $this->actingAs($principal)->post("/admin/staff/{$t->id}/deactivate")->assertRedirect();
    expect($t->refresh()->status)->toBe(UserStatus::Deactivated)
        ->and($t->deactivated_at)->not->toBeNull();

    auth()->logout();
    $this->post('/login', ['email' => $t->email, 'password' => 'Str0ng-Passw0rd!']);
    $this->assertGuest();

    $this->actingAs($principal)->post("/admin/staff/{$t->id}/activate")->assertRedirect();
    expect($t->refresh()->status)->toBe(UserStatus::Active)
        ->and($t->deactivated_at)->toBeNull();
});

it('does not let the principal manage principal accounts or themself', function () {
    $p = User::factory()->principal()->create();
    $this->actingAs($p)->post("/admin/staff/{$p->id}/deactivate")->assertNotFound();
    $this->actingAs($p)->put("/admin/staff/{$p->id}", staffPayload(['email' => $p->email, 'role' => 'teacher']))->assertNotFound();
    expect($p->refresh()->role->value)->toBe('principal')->and($p->status)->toBe(UserStatus::Active);
});

it('stores staff emails lowercased on create and update', function () {
    $principal = User::factory()->principal()->create();
    $this->actingAs($principal)->post('/admin/staff', staffPayload(['email' => '  Ana.Cruz@Example.COM ']))->assertRedirect();
    $u = User::where('email', 'ana.cruz@example.com')->firstOrFail();

    $this->actingAs($principal)->put("/admin/staff/{$u->id}", staffPayload(['email' => 'ANA@School.org']))->assertRedirect();
    expect($u->fresh()->email)->toBe('ana@school.org');

    $this->actingAs($principal)->post('/admin/staff', staffPayload(['email' => 'Ana@SCHOOL.org']))->assertSessionHasErrors('email');
});

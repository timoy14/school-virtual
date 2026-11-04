<?php

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function studentPayload(array $teacherIds, array $over = []): array
{
    return array_merge([
        'first_name' => 'Sam', 'last_name' => 'Reyes', 'student_id' => 'S-1001',
        'password' => 'Str0ng-Passw0rd!', 'teacher_ids' => $teacherIds,
    ], $over);
}

it('lets a teacher create a student linked to themself', function () {
    $t1 = User::factory()->teacher()->create();
    $this->actingAs($t1)->post('/admin/students', studentPayload([$t1->id]))->assertRedirect();

    $s = User::where('student_id', 'S-1001')->firstOrFail();
    expect($s->role->value)->toBe('student')->and($s->status)->toBe(UserStatus::Active)
        ->and($s->teachers->pluck('id')->all())->toBe([$t1->id]);
});

it('rejects linking to a teacher outside scope', function () {
    $t1 = User::factory()->teacher()->create();
    $t2 = User::factory()->teacher()->create();
    $this->actingAs($t1)->post('/admin/students', studentPayload([$t2->id]))->assertSessionHasErrors('teacher_ids.0');
    $this->actingAs($t1)->post('/admin/students', studentPayload([]))->assertSessionHasErrors('teacher_ids');
    expect(User::where('student_id', 'S-1001')->exists())->toBeFalse();
});

it('blocks duplicate student ids', function () {
    $t1 = User::factory()->teacher()->create();
    User::factory()->student()->create(['student_id' => 'S-1001']);
    $this->actingAs($t1)->post('/admin/students', studentPayload([$t1->id]))->assertSessionHasErrors('student_id');
});

it('forbids a teacher approving another teachers student', function () {
    $t1 = User::factory()->teacher()->create();
    $t2 = User::factory()->teacher()->create();
    $s2 = User::factory()->student()->pending()->create();
    $s2->teachers()->attach($t2);
    $this->actingAs($t1)->post("/admin/students/{$s2->id}/approve")->assertForbidden();
    expect($s2->fresh()->status)->toBe(UserStatus::Pending);
});

it('lets the head teacher approve a pending student of their teacher', function () {
    $a = User::factory()->headTeacher()->create();
    $t1 = User::factory()->teacher()->create(['head_teacher_id' => $a->id]);
    $s = User::factory()->student()->pending()->create();
    $s->teachers()->attach($t1);
    $this->actingAs($a)->post("/admin/students/{$s->id}/approve")->assertRedirect();
    expect($s->fresh()->status)->toBe(UserStatus::Active);
});

it('forbids a teacher changing teacher links', function () {
    $t1 = User::factory()->teacher()->create();
    $t2 = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $s->teachers()->attach($t1);
    $this->actingAs($t1)->put("/admin/students/{$s->id}", ['first_name' => 'X', 'last_name' => 'Y', 'teacher_ids' => [$t2->id]])->assertForbidden();
    expect($s->teachers()->pluck('users.id')->all())->toBe([$t1->id])->and($s->fresh()->first_name)->not->toBe('X');
});

it('lets a teacher edit names and a head teacher change links', function () {
    $a = User::factory()->headTeacher()->create();
    $t1 = User::factory()->teacher()->create(['head_teacher_id' => $a->id]);
    $t2 = User::factory()->teacher()->create(['head_teacher_id' => $a->id]);
    $s = User::factory()->student()->create();
    $s->teachers()->attach($t1);

    $this->actingAs($t1)->put("/admin/students/{$s->id}", ['first_name' => 'New', 'last_name' => 'Name'])->assertRedirect();
    expect($s->fresh()->first_name)->toBe('New');

    $this->actingAs($a)->put("/admin/students/{$s->id}", ['first_name' => 'New', 'last_name' => 'Name', 'teacher_ids' => [$t2->id]])->assertRedirect();
    expect($s->teachers()->pluck('users.id')->all())->toBe([$t2->id]);
});

it('lets the student log in after a password reset', function () {
    $t1 = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $s->teachers()->attach($t1);
    $this->actingAs($t1)->post("/admin/students/{$s->id}/reset-password", ['password' => 'Br4nd-New-Pass!'])->assertRedirect();
    expect(Hash::check('Br4nd-New-Pass!', $s->fresh()->password))->toBeTrue();

    auth()->logout();
    $this->post('/login', ['login' => $s->student_id, 'password' => 'Br4nd-New-Pass!'])->assertRedirect();
    $this->assertAuthenticatedAs($s);
});

it('deactivates and activates students, and 404s non-students', function () {
    $t1 = User::factory()->teacher()->create();
    $s = User::factory()->student()->create();
    $s->teachers()->attach($t1);
    $this->travelTo('2026-11-04 10:15:00');
    $this->actingAs($t1)->post("/admin/students/{$s->id}/deactivate")->assertRedirect();
    expect($s->fresh()->status)->toBe(UserStatus::Deactivated)
        ->and($s->fresh()->deactivated_at->format('Y-m-d H:i'))->toBe('2026-11-04 10:15');
    $this->actingAs($t1)->post("/admin/students/{$s->id}/activate")->assertRedirect();
    expect($s->fresh()->status)->toBe(UserStatus::Active)->and($s->fresh()->deactivated_at)->toBeNull();
    $this->actingAs($t1)->post("/admin/students/{$t1->id}/deactivate")->assertNotFound();
});

it('lists only manageable students and forbids students', function () {
    $t1 = User::factory()->teacher()->create();
    $mine = User::factory()->student()->create();
    $mine->teachers()->attach($t1);
    User::factory()->student()->create();
    $this->actingAs($t1)->get('/admin/students')->assertOk()
        ->assertInertia(fn ($p) => $p->component('Admin/Students/Index')->has('students', 1));
    $this->actingAs(User::factory()->principal()->create())->get('/admin/students')
        ->assertInertia(fn ($p) => $p->has('students', 2));
    $this->actingAs(User::factory()->student()->create())->get('/admin/students')->assertForbidden();
});

function linkedStudent(User ...$teachers): User
{
    $s = User::factory()->student()->create();
    $s->teachers()->attach(collect($teachers)->pluck('id')->all());

    return $s;
}

it('forbids a teacher from managing another teachers student', function () {
    $t1 = User::factory()->teacher()->create();
    $s2 = linkedStudent(User::factory()->teacher()->create());
    $this->actingAs($t1);
    $this->post("/admin/students/{$s2->id}/reset-password", ['password' => 'Br4nd-New-Pass!'])->assertForbidden();
    $this->put("/admin/students/{$s2->id}", ['first_name' => 'X', 'last_name' => 'Y'])->assertForbidden();
    $this->post("/admin/students/{$s2->id}/deactivate")->assertForbidden();
    $this->post("/admin/students/{$s2->id}/activate")->assertForbidden();
    expect($s2->fresh()->first_name)->not->toBe('X');
});

it('rejects a head teacher creating with an out-of-scope teacher', function () {
    $a = User::factory()->headTeacher()->create();
    $t2 = User::factory()->teacher()->create();
    $this->actingAs($a)->post('/admin/students', studentPayload([$t2->id]))->assertSessionHasErrors('teacher_ids.0');
});

it('keeps out-of-scope links when a head teacher edits links', function () {
    $a = User::factory()->headTeacher()->create();
    $t1 = User::factory()->teacher()->create(['head_teacher_id' => $a->id]);
    $t2 = User::factory()->teacher()->create();
    $s3 = linkedStudent($t1, $t2);
    $this->actingAs($a)->put("/admin/students/{$s3->id}", ['first_name' => 'A', 'last_name' => 'B', 'teacher_ids' => [$a->id]])->assertRedirect();
    expect($s3->teachers()->pluck('users.id')->sort()->values()->all())->toBe(collect([$a->id, $t2->id])->sort()->values()->all());
});

it('rejects approving a non-pending student and teacher links on approve', function () {
    $t1 = User::factory()->teacher()->create();
    $active = linkedStudent($t1);
    $this->actingAs($t1)->post("/admin/students/{$active->id}/approve")->assertStatus(409);

    $pending = User::factory()->student()->pending()->create();
    $pending->teachers()->attach($t1);
    $this->actingAs($t1)->post("/admin/students/{$pending->id}/approve", ['teacher_ids' => [$t1->id]])->assertForbidden();
    expect($pending->fresh()->status)->toBe(UserStatus::Pending);
});

it('lets the principal list pending students and approve one', function () {
    $t1 = User::factory()->teacher()->create();
    $pending = User::factory()->student()->pending()->create();
    $pending->teachers()->attach($t1);
    $p = User::factory()->principal()->create();
    $this->actingAs($p)->get('/admin/students?status=pending')->assertOk()
        ->assertInertia(fn ($pg) => $pg->where('tab', 'pending')->has('students', 1));
    $this->actingAs($p)->post("/admin/students/{$pending->id}/approve")->assertRedirect();
    expect($pending->fresh()->status)->toBe(UserStatus::Active);
});

it('does not serve stale hierarchy memos to a later request in the same process', function () {
    $p = User::factory()->principal()->create();
    $teacher = User::factory()->teacher()->create();

    $this->actingAs($p)->get('/admin/students')
        ->assertInertia(fn ($page) => $page->has('students', 0));
    $this->actingAs($p)->post('/admin/students', studentPayload([$teacher->id]))->assertRedirect();
    $this->actingAs($p)->get('/admin/students')
        ->assertInertia(fn ($page) => $page->has('students', 1));
});

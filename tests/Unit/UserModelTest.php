<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('links students to many teachers', function () {
    $student = User::factory()->student()->create();
    $teachers = User::factory()->teacher()->count(2)->create();

    $student->teachers()->attach($teachers);

    expect($student->teachers)->toHaveCount(2);
    expect($teachers[0]->students->contains($student))->toBeTrue();
});

it('groups teachers under a head teacher', function () {
    $head = User::factory()->headTeacher()->create();
    $teacher = User::factory()->teacher()->create(['head_teacher_id' => $head->id]);

    expect($head->teachersUnder->contains($teacher))->toBeTrue();
    expect($teacher->headTeacher->is($head))->toBeTrue();
});

it('enforces unique student_id', function () {
    User::factory()->student()->create(['student_id' => '2024-001']);

    User::factory()->student()->create(['student_id' => '2024-001']);
})->throws(QueryException::class);

it('builds full_name', function () {
    $user = User::factory()->make(['first_name' => 'Maria', 'last_name' => 'Santos']);

    expect($user->full_name)->toBe('Maria Santos');
});

it('exposes role helpers, scopes and statuses', function () {
    $principal = User::factory()->principal()->create();
    $head = User::factory()->headTeacher()->create();
    $student = User::factory()->student()->pending()->create();

    expect($principal->isPrincipal())->toBeTrue();
    expect($head->isHeadTeacher())->toBeTrue()->and($head->teaches())->toBeTrue();
    expect($student->isStudent())->toBeTrue()->and($student->email)->toBeNull();
    expect(User::role(Role::Student)->count())->toBe(1);
    expect(User::active()->count())->toBe(2);
    expect(Role::Principal->isStaff())->toBeTrue();
    expect(Role::Student->isStaff())->toBeFalse();
});

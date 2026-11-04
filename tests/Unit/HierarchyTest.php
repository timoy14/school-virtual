<?php

use App\Models\User;
use App\Services\Hierarchy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->h = app(Hierarchy::class);
    $this->P = User::factory()->principal()->create();
    $this->A = User::factory()->headTeacher()->create();
    $this->B = User::factory()->headTeacher()->create();
    $this->T1 = User::factory()->teacher()->create(['head_teacher_id' => $this->A->id]);
    $this->T2 = User::factory()->teacher()->create(['head_teacher_id' => $this->B->id]);
    $this->S1 = User::factory()->student()->create();
    $this->S2 = User::factory()->student()->create();
    $this->S3 = User::factory()->student()->create();
    $this->S1->teachers()->attach($this->T1);
    $this->S2->teachers()->attach($this->T2);
    $this->S3->teachers()->attach([$this->T1->id, $this->T2->id]);
});

function ids(...$users): array
{
    return collect($users)->map->id->sort()->values()->all();
}

function sorted($collection): array
{
    return $collection->sort()->values()->all();
}

it('lets the principal see everyone', function () {
    expect($this->h->visibleUserIds($this->P))->toHaveCount(User::count());
    expect($this->h->canViewAttendanceOf($this->P, $this->S2))->toBeTrue();
});

it('limits a head teacher to self, own teachers and their students', function () {
    expect(sorted($this->h->visibleUserIds($this->A)))
        ->toBe(ids($this->A, $this->T1, $this->S1, $this->S3));
    expect($this->h->canViewAttendanceOf($this->A, $this->S3))->toBeTrue();
    expect($this->h->canViewAttendanceOf($this->A, $this->T1))->toBeTrue();
    foreach ([$this->B, $this->T2, $this->S2, $this->P] as $other) {
        expect($this->h->canViewAttendanceOf($this->A, $other))->toBeFalse();
    }
});

it('limits a teacher to self and own students', function () {
    expect(sorted($this->h->visibleUserIds($this->T1)))->toBe(ids($this->T1, $this->S1, $this->S3));
    expect($this->h->canViewAttendanceOf($this->T1, $this->A))->toBeFalse();
    expect($this->h->canViewAttendanceOf($this->T1, $this->T2))->toBeFalse();
    expect($this->h->canViewAttendanceOf($this->T1, $this->S2))->toBeFalse();
});

it('limits a student to self', function () {
    expect(sorted($this->h->visibleUserIds($this->S1)))->toBe(ids($this->S1));
    expect($this->h->canViewAttendanceOf($this->S1, $this->S3))->toBeFalse();
});

it('computes manageable students', function () {
    expect(sorted($this->h->manageableStudentIds($this->P)))->toBe(ids($this->S1, $this->S2, $this->S3));
    expect(sorted($this->h->manageableStudentIds($this->A)))->toBe(ids($this->S1, $this->S3));
    expect(sorted($this->h->manageableStudentIds($this->T2)))->toBe(ids($this->S2, $this->S3));
    expect($this->h->manageableStudentIds($this->S1))->toBeEmpty();
});

it('checks canManageStudent', function () {
    expect($this->h->canManageStudent($this->T1, $this->S2))->toBeFalse();
    expect($this->h->canManageStudent($this->A, $this->S3))->toBeTrue();
    expect($this->h->canManageStudent($this->P, $this->S2))->toBeTrue();
    expect($this->h->canManageStudent($this->A, $this->T1))->toBeFalse();
    expect($this->h->canManageStudent($this->S1, $this->S1))->toBeFalse();
});

it('computes assignable teachers', function () {
    expect(sorted($this->h->assignableTeacherIds($this->A)))->toBe(ids($this->A, $this->T1));
    expect(sorted($this->h->assignableTeacherIds($this->T1)))->toBe(ids($this->T1));
    expect(sorted($this->h->assignableTeacherIds($this->P)))->toBe(ids($this->A, $this->B, $this->T1, $this->T2));
    expect($this->h->assignableTeacherIds($this->S1))->toBeEmpty();
});

it('includes pending and deactivated users', function () {
    $pending = User::factory()->student()->pending()->create();
    $pending->teachers()->attach($this->T1);
    $gone = User::factory()->student()->deactivated()->create();
    $gone->teachers()->attach($this->T1);

    expect($this->h->visibleUserIds($this->T1))->toContain($pending->id, $gone->id);
    expect($this->h->manageableStudentIds($this->A))->toContain($pending->id, $gone->id);
});

it('only counts teachers under a head teacher', function () {
    $student = User::factory()->student()->create(['head_teacher_id' => $this->A->id]);
    $otherHead = User::factory()->headTeacher()->create(['head_teacher_id' => $this->A->id]);
    $student->teachers()->attach($this->T2);

    foreach ([$this->h->visibleUserIds($this->A), $this->h->assignableTeacherIds($this->A)] as $set) {
        expect($set)->not->toContain($student->id, $otherHead->id);
    }
    expect($this->h->manageableStudentIds($this->A))->not->toContain($student->id);
});

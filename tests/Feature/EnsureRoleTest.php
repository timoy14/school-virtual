<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

beforeEach(function () {
    Route::middleware(['web', 'auth', 'role:principal,head_teacher'])
        ->get('/_role-test', fn () => 'ok');
});

it('allows listed roles', function () {
    $this->actingAs(User::factory()->principal()->create())->get('/_role-test')->assertOk();
    $this->actingAs(User::factory()->headTeacher()->create())->get('/_role-test')->assertOk();
});

it('forbids other roles', function () {
    $this->actingAs(User::factory()->teacher()->create())->get('/_role-test')->assertForbidden();
    $this->actingAs(User::factory()->student()->create())->get('/_role-test')->assertForbidden();
});

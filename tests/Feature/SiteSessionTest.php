<?php

use App\Models\SiteSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('login creates an open site session', function () {
    $user = User::factory()->create();

    $this->post('/login', ['login' => $user->email, 'password' => 'password']);

    $row = SiteSession::where('user_id', $user->id)->first();
    expect($row)->not->toBeNull()
        ->and($row->logged_out_at)->toBeNull()
        ->and($row->ended_by)->toBeNull();
    expect(session('site_session_id'))->toBe($row->id);
});

test('logout closes the site session with logout', function () {
    $user = User::factory()->create();
    $this->post('/login', ['login' => $user->email, 'password' => 'password']);

    $this->post('/logout');

    $row = SiteSession::where('user_id', $user->id)->first();
    expect($row->logged_out_at)->not->toBeNull()
        ->and($row->ended_by)->toBe('logout');
});

test('middleware updates last_seen_at at most once a minute', function () {
    $user = User::factory()->create();
    $this->post('/login', ['login' => $user->email, 'password' => 'password']);
    $row = SiteSession::first();

    $this->get('/dashboard');
    expect($row->fresh()->last_seen_at->equalTo($row->last_seen_at))->toBeTrue();

    $this->travel(2)->minutes();
    $this->get('/dashboard');
    expect($row->fresh()->last_seen_at->greaterThan($row->last_seen_at))->toBeTrue();
});

test('middleware tolerates missing site session id', function () {
    $this->actingAs(User::factory()->create())->get('/dashboard')->assertSuccessful();
    expect(SiteSession::count())->toBe(0);
});

test('close-stale closes expired sessions at last_seen_at', function () {
    config(['session.lifetime' => 120]);
    $user = User::factory()->create();
    $stale = SiteSession::create([
        'user_id' => $user->id, 'session_key' => 'a',
        'logged_in_at' => now()->subHours(4), 'last_seen_at' => now()->subHours(3),
    ]);
    $fresh = SiteSession::create([
        'user_id' => $user->id, 'session_key' => 'b',
        'logged_in_at' => now()->subHour(), 'last_seen_at' => now()->subMinutes(5),
    ]);

    $this->artisan('sessions:close-stale')->assertSuccessful();

    $stale->refresh();
    expect($stale->ended_by)->toBe('expired')
        ->and($stale->logged_out_at->equalTo($stale->last_seen_at))->toBeTrue();
    expect($fresh->fresh()->logged_out_at)->toBeNull();
});

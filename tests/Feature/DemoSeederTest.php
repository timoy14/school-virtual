<?php

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Room;
use App\Models\User;
use App\Services\RoomSchedule;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('seeds demo data with rooms open now', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class); // idempotent

    expect(User::role(Role::Principal)->count())->toBe(1)
        ->and(User::role(Role::HeadTeacher)->count())->toBe(1)
        ->and(User::role(Role::Teacher)->count())->toBe(2)
        ->and(User::role(Role::Student)->active()->count())->toBe(12)
        ->and(User::role(Role::Student)->where('status', UserStatus::Pending)->count())->toBe(1)
        ->and(Room::count())->toBe(2);

    $head = User::where('email', 'head@demo.test')->first();
    expect($head->teachersUnder()->count())->toBe(2);

    $s6 = User::where('student_id', 'S-0006')->first();
    expect($s6->teachers()->count())->toBe(2);

    $math = Room::where('name', 'Math 7-A')->first();
    expect($math->students()->count())->toBe(6)
        ->and($math->owner->email)->toBe('teacher1@demo.test')
        ->and((new RoomSchedule($math))->currentWindow(CarbonImmutable::now()))->not->toBeNull();

    $science = Room::where('name', 'Science 7-B')->first();
    expect((new RoomSchedule($science))->currentWindow(CarbonImmutable::now()))->not->toBeNull();
});

it('refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => $this->seed(DemoSeeder::class))->toThrow(RuntimeException::class);
    expect(User::count())->toBe(0);
});

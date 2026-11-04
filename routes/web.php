<?php

use App\Enums\UserStatus;
use App\Http\Controllers\Admin\StaffController;
use App\Http\Controllers\Admin\StudentController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\HandController;
use App\Http\Controllers\LiveKitWebhookController;
use App\Http\Controllers\RoomCancellationController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\RoomJoinController;
use App\Http\Controllers\RoomModerationController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::inertia('/', 'Welcome')->name('home');

Route::get('signup/name-check', function (Request $request) {
    $request->validate(['first_name' => ['required', 'string'], 'last_name' => ['required', 'string']]);

    return response()->json(['exists' => User::query()
        ->whereRaw('lower(first_name) = ?', [mb_strtolower(trim($request->query('first_name')))])
        ->whereRaw('lower(last_name) = ?', [mb_strtolower(trim($request->query('last_name')))])
        ->exists()]);
})->middleware('throttle:20,1')->name('signup.name-check');

Route::middleware('auth')->group(function () {
    Route::get('pending', function (Request $request) {
        return $request->user()->status === UserStatus::Pending
            ? Inertia::render('Pending')
            : redirect()->route('dashboard');
    })->name('pending');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::redirect('dashboard', '/rooms')->name('dashboard');
    Route::get('rooms', [RoomController::class, 'index'])->name('rooms.index');
    Route::get('rooms/{room}', [RoomJoinController::class, 'show'])->whereNumber('room')->name('rooms.show');
    Route::post('rooms/{room}/join', [RoomJoinController::class, 'join'])->whereNumber('room')->name('rooms.join');
    Route::post('rooms/{room}/participants/{user}/mute', [RoomModerationController::class, 'mute'])
        ->whereNumber(['room', 'user'])->name('rooms.mute');

    Route::whereNumber(['room', 'message', 'user'])->group(function () {
        Route::get('rooms/{room}/messages', [ChatController::class, 'index'])->name('rooms.messages.index');
        Route::post('rooms/{room}/messages', [ChatController::class, 'store'])->middleware('throttle:30,1')->name('rooms.messages.store');
        Route::delete('rooms/{room}/messages/{message}', [ChatController::class, 'destroy'])->name('rooms.messages.destroy');
        Route::get('rooms/{room}/hands', [HandController::class, 'index'])->name('rooms.hands.index');
        Route::post('rooms/{room}/hand', [HandController::class, 'raise'])->middleware('throttle:30,1')->name('rooms.hand.raise');
        Route::delete('rooms/{room}/hand/{user}', [HandController::class, 'lower'])->name('rooms.hand.lower');
    });

    Route::middleware('role:principal')->prefix('admin/staff')->name('admin.staff.')->group(function () {
        Route::get('/', [StaffController::class, 'index'])->name('index');
        Route::post('/', [StaffController::class, 'store'])->name('store');
        Route::put('{user}', [StaffController::class, 'update'])->name('update');
        Route::post('{user}/deactivate', [StaffController::class, 'deactivate'])->name('deactivate');
        Route::post('{user}/activate', [StaffController::class, 'activate'])->name('activate');
    });

    Route::middleware('role:principal,head_teacher,teacher')->prefix('admin/students')->name('admin.students.')->group(function () {
        Route::get('/', [StudentController::class, 'index'])->name('index');
        Route::post('/', [StudentController::class, 'store'])->name('store');
        Route::put('{student}', [StudentController::class, 'update'])->name('update');
        Route::post('{student}/approve', [StudentController::class, 'approve'])->name('approve');
        Route::post('{student}/reset-password', [StudentController::class, 'resetPassword'])->name('reset-password');
        Route::post('{student}/deactivate', [StudentController::class, 'deactivate'])->name('deactivate');
        Route::post('{student}/activate', [StudentController::class, 'activate'])->name('activate');
    });

    Route::middleware('role:principal,head_teacher,teacher')->prefix('attendance')->name('attendance.')->group(function () {
        Route::get('/', [AttendanceController::class, 'index'])->name('index');
        Route::get('export', [AttendanceController::class, 'export'])->name('export');
        Route::get('logins/export', [AttendanceController::class, 'exportLogins'])->name('logins.export');
    });

    Route::middleware('role:principal,head_teacher,teacher')->prefix('rooms')->name('rooms.')->group(function () {
        Route::get('create', [RoomController::class, 'create'])->name('create');
        Route::post('/', [RoomController::class, 'store'])->name('store');
        Route::get('{room}/edit', [RoomController::class, 'edit'])->name('edit');
        Route::put('{room}', [RoomController::class, 'update'])->name('update');
        Route::delete('{room}', [RoomController::class, 'destroy'])->name('destroy');
        Route::post('{room}/cancellations', [RoomCancellationController::class, 'store'])->name('cancellations.store');
        Route::delete('{room}/cancellations/{date}', [RoomCancellationController::class, 'destroy'])->name('cancellations.destroy');
    });
});

Route::post('livekit/webhook', LiveKitWebhookController::class)
    ->middleware('throttle:600,1')->name('livekit.webhook');

require __DIR__.'/settings.php';

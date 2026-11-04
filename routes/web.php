<?php

use App\Enums\UserStatus;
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
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';

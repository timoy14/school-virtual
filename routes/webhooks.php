<?php

use App\Http\Controllers\LiveKitWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Server-to-server webhooks. Registered outside the `web` group (no session, cookies, CSRF or
| site-session tracking) and without a throttle: the request signature is the authentication,
| and dropping LiveKit events would corrupt attendance.
*/

Route::post('livekit/webhook', LiveKitWebhookController::class)->name('livekit.webhook');

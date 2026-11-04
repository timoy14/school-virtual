<?php

namespace App\Listeners;

use App\Models\SiteSession;
use Illuminate\Auth\Events\Login;

class RecordLogin
{
    public function handle(Login $event): void
    {
        if (! app()->bound('session.store')) {
            return;
        }

        $session = app('session.store');

        $site = SiteSession::create([
            'user_id' => $event->user->getAuthIdentifier(),
            'session_key' => $session->getId(),
            'logged_in_at' => now(),
            'last_seen_at' => now(),
        ]);

        $session->put('site_session_id', $site->id);
    }
}

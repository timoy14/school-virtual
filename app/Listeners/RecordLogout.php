<?php

namespace App\Listeners;

use App\Models\SiteSession;
use Illuminate\Auth\Events\Logout;

class RecordLogout
{
    public function handle(Logout $event): void
    {
        if (! app()->bound('session.store')) {
            return;
        }

        $id = app('session.store')->get('site_session_id');

        if (! $id) {
            return;
        }

        SiteSession::query()
            ->whereKey($id)
            ->whereNull('logged_out_at')
            ->update(['logged_out_at' => now(), 'ended_by' => 'logout']);
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\SiteSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrackSiteSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && $request->hasSession()) {
            $id = $request->session()->get('site_session_id');

            if ($id) {
                SiteSession::query()
                    ->whereKey($id)
                    ->whereNull('logged_out_at')
                    ->where('last_seen_at', '<=', now()->subMinute())
                    ->update(['last_seen_at' => now()]);
            }
        }

        return $next($request);
    }
}

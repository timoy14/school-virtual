<?php

namespace App\Http\Middleware;

use App\Models\SiteSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class TrackSiteSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && $request->hasSession()) {
            $id = $request->session()->get('site_session_id');

            // Cache gate: at most one DB write attempt per session per minute.
            if ($id && Cache::add("site-seen:{$id}", 1, 60)) {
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

<?php

namespace App\Console\Commands;

use App\Models\SiteSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CloseStaleSessions extends Command
{
    protected $signature = 'sessions:close-stale';

    protected $description = 'Close site sessions that have been idle longer than the session lifetime';

    public function handle(): int
    {
        $cutoff = now()->subMinutes((int) config('session.lifetime'));

        $count = SiteSession::query()
            ->whereNull('logged_out_at')
            ->where('last_seen_at', '<', $cutoff)
            ->update(['logged_out_at' => DB::raw('last_seen_at'), 'ended_by' => 'expired']);

        $this->info("Closed {$count} stale session(s).");

        return self::SUCCESS;
    }
}

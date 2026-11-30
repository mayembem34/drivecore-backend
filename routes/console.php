<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('drivecore:heartbeat')->everyMinute()->withoutOverlapping(5);
Schedule::command('drivecore:check')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('sanctum:prune-expired --hours=24')->daily()->withoutOverlapping();

Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('drivecore:prune-meeting-signaling', function (): void {
    DB::table('meeting_peers')->where('last_seen_at', '<', now()->subSeconds(15))->delete();
    DB::table('meeting_signals')->where('created_at', '<', now()->subSeconds(60))->delete();
})->purpose('Remove expired native meeting peers and signaling payloads');

Schedule::command('drivecore:prune-meeting-signaling')->everyMinute()->withoutOverlapping();

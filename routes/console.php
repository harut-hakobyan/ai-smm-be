<?php
use Illuminate\Support\Facades\Schedule;

Schedule::command('queue:prune-batches --hours=48')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::command('social:sync-instagram')->hourly()->withoutOverlapping(55);
Schedule::command('social:refresh-learning')->dailyAt('03:15')->withoutOverlapping(120);
Schedule::command('social:refresh-audience-intelligence --limit=8')
    ->everySixHours()
    ->withoutOverlapping(180);
Schedule::command('social:publish-due')->everyMinute()->withoutOverlapping(1);
Schedule::command('social:reconcile-conversations --limit=100')
    ->everyTenMinutes()
    ->withoutOverlapping(8);

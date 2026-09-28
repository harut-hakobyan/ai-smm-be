<?php
use Illuminate\Support\Facades\Schedule;

Schedule::command('queue:prune-batches --hours=48')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::command('social:sync-instagram')->hourly()->withoutOverlapping(55);
Schedule::command('social:sync-websites')->hourlyAt(25)->withoutOverlapping(50);
Schedule::command('social:capture-performance --limit=100')->everyTenMinutes()->withoutOverlapping(9);
Schedule::command('social:refresh-learning')->dailyAt('03:15')->withoutOverlapping(120);
Schedule::command('social:publish-due')->everyMinute()->withoutOverlapping(1);

Schedule::command('social:reconcile-conversations --limit=100')->everyTenMinutes()->withoutOverlapping(8);

Schedule::command('social:analyze-instagram-visuals --limit=12')
    ->dailyAt('04:10')
    ->withoutOverlapping(120);

Schedule::command('social:plan-experiments')
    ->dailyAt('04:40')
    ->withoutOverlapping(120);

Schedule::command('social:evaluate-experiments')
    ->cron('20 */6 * * *')
    ->withoutOverlapping(120);

Schedule::command('social:refresh-trends')
    ->dailyAt('05:10')
    ->withoutOverlapping(180);

Schedule::command('social:refresh-market-intelligence')
    ->hourlyAt(50)
    ->withoutOverlapping(50);

Schedule::command('social:analyze-instagram-reels --limit=8')
    ->dailyAt('05:40')
    ->withoutOverlapping(180);

Schedule::command('social:analyze-source-images --limit=20')
    ->hourlyAt(5)
    ->withoutOverlapping(180);

Schedule::command('social:analyze-source-videos --limit=12')
    ->hourlyAt(15)
    ->withoutOverlapping(180);

Schedule::command('social:import-instagram-media --limit=20')
    ->dailyAt('06:10')
    ->withoutOverlapping(240);

Schedule::command('social:run-autopilot')
    ->hourlyAt(35)
    ->withoutOverlapping(50);

Schedule::command('social:refresh-instagram-capabilities')
    ->dailyAt('04:40')
    ->withoutOverlapping(120);

Schedule::command('social:verify-paid-growth-meta-paused --limit=100')
    ->everyFiveMinutes()
    ->withoutOverlapping(4);

Schedule::command('social:capture-paid-growth-meta-performance --limit=100')
    ->everyFifteenMinutes()
    ->withoutOverlapping(14);

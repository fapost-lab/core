<?php

declare(strict_types=1);

use App\Domains\Forms\Jobs\PruneFormUploadsJob;
use App\Jobs\Media\CleanupSoftDeletedMediaJob;
use Illuminate\Support\Facades\Schedule;

Schedule::command('logs:prune-flow')->dailyAt('03:00');
Schedule::command('conversations:prune')->dailyAt('03:15');
Schedule::command('logs:create-partition')->monthlyOn(1, '00:00');
Schedule::command('conversations:create-partition')->dailyAt('02:45');
Schedule::job(new CleanupSoftDeletedMediaJob())->dailyAt('03:30');
// Files uploaded for a form that no submission claimed, once their link is over.
Schedule::job(new PruneFormUploadsJob())->hourly();
Schedule::command('flow:sweep-subflow-timeouts')->everyMinute()->withoutOverlapping();
// A pass killed mid-way must not silence the sweeper for the default 24 h mutex.
Schedule::command('flow:sweep-overdue-automation-runs')->everyMinute()->withoutOverlapping(5);
// Same: a pass runs real flow steps and can be killed mid-way.
Schedule::command('flow:sweep-form-timeouts')->everyMinute()->withoutOverlapping(5);
Schedule::command('flow:fire-scheduled-triggers')->everyMinute()->withoutOverlapping();
Schedule::command('flow:rebuild-schedule-registry')->hourly()->withoutOverlapping();
Schedule::command('support-access:prune')->dailyAt('03:45');
Schedule::command('limit-refusals:prune')->dailyAt('04:00');
Schedule::command('audit:prune')->dailyAt('04:15');
Schedule::command('credentials:refresh-oauth2-grants')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('api-tokens:notify-expiring')->dailyAt('09:00')->withoutOverlapping();
Schedule::command('flow:prune-automation-runs')->dailyAt('04:30')->withoutOverlapping();
Schedule::command('flow:prune-session-history')->dailyAt('04:45')->withoutOverlapping();
// After the automation run prune, so the versions its deleted runs held are freed the same night.
Schedule::command('flow:prune-versions')->dailyAt('05:00')->withoutOverlapping();
// A segment that stopped moving (a killed worker, a lost job) is queued again; the lease keeps a live one from doubling.
Schedule::command('erasures:resume')->everyFifteenMinutes()->withoutOverlapping(10);
// Expired archives, stalled builds and orphaned files of the workspace exports; runs on the export queue's worker.
Schedule::command('exports:prune')->hourly()->withoutOverlapping(10);
Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::command('tenants:start-deletions')->everyMinute()->withoutOverlapping();

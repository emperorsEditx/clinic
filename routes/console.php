<?php

use App\Enums\FollowUpStatus;
use App\Models\FollowUp;
use App\Services\MedicationService;
use App\Support\Desktop\DailyCatchUp;
use App\Support\Desktop\Desktop;
use App\Support\Desktop\DesktopBackup;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('clinic:daily-maintenance', function (MedicationService $medications) {
    $completed = $medications->completeExpiredCourses();
    $missed = FollowUp::query()->where('status', FollowUpStatus::Pending->value)
        ->whereDate('follow_up_date', '<', now()->subDays(30)->toDateString())
        ->update(['status' => FollowUpStatus::Missed->value, 'updated_at' => now()]);
    $this->info("Medication courses completed: $completed; follow-ups marked missed: $missed");
})->purpose('Complete elapsed medication courses and close stale follow-ups');

Artisan::command('clinic:desktop-backup {--force : Back up even if a backup was already made today} {--folder : Only print the backup folder, for the launcher tray menu}', function (DesktopBackup $backups) {
    if ($this->option('folder')) {
        $this->line($backups->folder());

        return 0;
    }
    if (! $this->option('force') && $backups->backedUpToday()) {
        $this->info('A backup was already made today.');

        return 0;
    }
    $this->info('Backup written to '.$backups->create());

    return 0;
})->purpose('Desktop only: back up the SQLite database and stored files to the backup folder');

if (Desktop::running()) {
    // Desktop: the scheduler only ticks while the app is open, so daily work catches up on the first
    // minute the app is open at or after its time (see DailyCatchUp). Backups use DesktopBackup, not
    // spatie/laravel-backup, because the laptop has no mysqldump.
    DailyCatchUp::schedule(Schedule::command('clinic:daily-maintenance'), 'daily-maintenance', '00:15')
        ->withoutOverlapping();
    DailyCatchUp::schedule(Schedule::command('clinic:desktop-backup'), 'desktop-backup', '10:00')
        ->withoutOverlapping();
} else {
    // Web/Docker (VPS): cron runs the scheduler around the clock.
    Schedule::command('clinic:daily-maintenance')->dailyAt('00:15')->withoutOverlapping();
    Schedule::command('backup:clean')->daily()->at('01:00')->when(fn () => config('clinic.backup_enabled', false));
    Schedule::command('backup:run')->daily()->at('01:30')->when(fn () => config('clinic.backup_enabled', false));
}

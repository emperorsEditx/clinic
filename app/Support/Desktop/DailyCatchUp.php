<?php

namespace App\Support\Desktop;

use App\Models\ClinicSetting;
use App\Support\Settings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Daily tasks for a laptop that is often switched off.
 *
 * NativePHP runs `schedule:run` once a minute, but only while the app is open, so a plain
 * dailyAt('00:15') is silently skipped on every day the laptop is off at 00:15. On the desktop each
 * daily task is instead checked every minute and runs once per calendar day, as soon as the app is open
 * at or after its time. The last successful run is stored in clinic_settings
 * (key "task_last_run.<name>") so it survives restarts and cache clears.
 *
 * The web/Docker deployment keeps its fixed dailyAt() schedule and never uses this class.
 */
final class DailyCatchUp
{
    public const KEY_PREFIX = 'task_last_run.';

    /** Schedule $event to run once a day at or after $time (HH:MM, app timezone), catching up missed days. */
    public static function schedule(Event $event, string $name, string $time): Event
    {
        return $event->everyMinute()
            ->name('catch-up:'.$name)
            ->when(fn () => self::due($name, $time))
            ->onSuccess(fn () => self::markRan($name));
    }

    public static function due(string $name, string $time, ?Carbon $now = null): bool
    {
        $now ??= now();
        if ($now->lt($now->copy()->setTimeFromTimeString($time))) {
            return false;
        }

        $last = self::lastRun($name);

        return $last === null || $last->lt($now->copy()->startOfDay());
    }

    public static function lastRun(string $name): ?Carbon
    {
        try {
            // Read the row directly: the cached settings may be stale in this long-lived process.
            $value = ClinicSetting::query()->where('key', self::KEY_PREFIX.$name)->value('value');
        } catch (Throwable) {
            return null;
        }

        return blank($value) ? null : Carbon::parse((string) $value);
    }

    public static function markRan(string $name, ?Carbon $at = null): void
    {
        app(Settings::class)->set([self::KEY_PREFIX.$name => ($at ?? now())->toIso8601String()]);
    }
}

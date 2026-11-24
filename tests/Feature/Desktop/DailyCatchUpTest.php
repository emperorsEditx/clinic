<?php

namespace Tests\Feature\Desktop;

use App\Support\Desktop\DailyCatchUp;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Tests\TestCase;

class DailyCatchUpTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_not_due_before_its_time_on_a_new_day(): void
    {
        Carbon::setTestNow('2026-11-24 00:10:00');

        $this->assertFalse(DailyCatchUp::due('daily-maintenance', '00:15'));
    }

    public function test_due_once_its_time_has_passed_and_then_not_again_that_day(): void
    {
        Carbon::setTestNow('2026-11-24 00:15:00');
        $this->assertTrue(DailyCatchUp::due('daily-maintenance', '00:15'));

        DailyCatchUp::markRan('daily-maintenance');
        Carbon::setTestNow('2026-11-24 23:59:00');

        $this->assertFalse(DailyCatchUp::due('daily-maintenance', '00:15'));
    }

    public function test_missed_run_catches_up_when_the_laptop_is_opened_later(): void
    {
        DailyCatchUp::markRan('daily-maintenance', Carbon::parse('2026-11-20 00:15:00'));

        // Laptop was off for days; opened mid-morning.
        Carbon::setTestNow('2026-11-24 09:42:00');

        $this->assertTrue(DailyCatchUp::due('daily-maintenance', '00:15'));
    }

    public function test_desktop_schedule_runs_maintenance_once_and_records_it(): void
    {
        $event = $this->desktopMaintenanceEvent();
        $this->assertSame('* * * * *', $event->expression);
        Carbon::setTestNow('2026-11-24 09:42:00');

        // schedule:run would start the command in a separate process; check the filter and fire the
        // success hooks the way the scheduler does when the command exits 0.
        $this->assertTrue($event->filtersPass($this->app));
        $event->finish($this->app, 0);
        $this->assertTrue(DailyCatchUp::lastRun('daily-maintenance')->equalTo(now()));

        Carbon::setTestNow('2026-11-24 09:43:00');
        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_failed_run_is_retried_the_next_minute(): void
    {
        $event = $this->desktopMaintenanceEvent();
        Carbon::setTestNow('2026-11-24 09:42:00');

        $event->finish($this->app, 1);

        $this->assertNull(DailyCatchUp::lastRun('daily-maintenance'));
        $this->assertTrue($event->filtersPass($this->app));
    }

    public function test_web_deployment_keeps_its_fixed_daily_schedule(): void
    {
        $events = collect(app(Schedule::class)->events());

        $maintenance = $events->first(fn ($e) => str_contains((string) $e->command, 'clinic:daily-maintenance'));
        $this->assertSame('15 0 * * *', $maintenance->expression);
        $this->assertTrue($events->contains(fn ($e) => str_contains((string) $e->command, 'backup:run')));
    }

    /** routes/console.php is loaded before a test can flip the desktop flag, so rebuild the schedule. */
    private function desktopMaintenanceEvent(): Event
    {
        config(['clinic.desktop' => true]);
        $this->app->forgetInstance(Schedule::class);
        $this->app->singleton(Schedule::class, fn () => new Schedule);
        ScheduleFacade::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        $events = collect(app(Schedule::class)->events());
        $this->assertFalse($events->contains(fn ($e) => str_contains((string) $e->command, 'backup:')));

        return $events->sole(fn ($e) => str_contains((string) $e->command, 'clinic:daily-maintenance'));
    }
}

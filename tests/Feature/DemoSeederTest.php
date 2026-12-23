<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Patient;
use App\Models\Visit;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_builds_history_and_a_live_queue_and_does_not_repeat_itself(): void
    {
        $this->seed(DemoSeeder::class);

        $this->assertSame(40, Patient::query()->count());
        $this->assertSame(63, DB::table('consultations')->where('status', 'completed')->count());
        $today = Appointment::query()->whereDate('appointment_date', today())->get();
        $this->assertCount(10, $today);
        $this->assertTrue($today->every(fn (Appointment $a) => $a->token_number !== null));
        $this->assertSame(0, Visit::query()->where('visit_at', '>', now())->count());
        foreach (['requested', 'sample_collected', 'processing', 'completed', 'reviewed', 'cancelled'] as $status) {
            $this->assertDatabaseHas('laboratory_requests', ['status' => $status]);
        }
        $this->assertGuest();

        $this->seed(DemoSeeder::class);
        $this->assertSame(40, Patient::query()->count());
        $this->assertDatabaseCount('appointments', 73);
    }

    public function test_it_works_just_after_midnight_and_around_new_year(): void
    {
        Carbon::setTestNow('2027-01-01 00:03:00');
        $this->seed(DemoSeeder::class);

        $this->assertSame('2027-01-01 00:03:00', now()->toDateTimeString());
        $this->assertSame(0, Visit::query()->where('visit_at', '>', now())->count());
    }

    public function test_it_refuses_a_database_with_other_patients(): void
    {
        $this->patient();
        $this->expectException(RuntimeException::class);
        $this->seed(DemoSeeder::class);
    }

    public function test_it_refuses_production(): void
    {
        $this->app['env'] = 'production';
        try {
            (new DemoSeeder)->run();
            $this->fail('The seeder ran in production.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('patients', 0);
        } finally {
            $this->app['env'] = 'testing';
        }
    }
}

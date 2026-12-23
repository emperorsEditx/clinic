<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AppointmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TokenTest extends TestCase
{
    use RefreshDatabase;

    private User $reception;

    private User $doctor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->reception = $this->receptionist();
        $this->doctor = $this->doctor();
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'doctor_id' => $this->doctor->id, 'appointment_date' => today()->addDay()->toDateString(),
            'appointment_time' => '10:00', 'appointment_type' => settings()->appointmentTypes()[0], 'reason' => 'Private reason',
        ];
    }

    private function book(array $overrides = []): Appointment
    {
        return app(AppointmentService::class)->create($this->payload($overrides) + ['patient_id' => $this->patient()->id], $this->reception);
    }

    public function test_tokens_count_per_doctor_and_day_in_booking_order(): void
    {
        $other = $this->doctor();
        $this->assertSame(1, $this->book(['appointment_time' => '15:00'])->token_number);
        $this->assertSame(2, $this->book(['appointment_time' => '09:00'])->token_number);
        $this->assertSame(1, $this->book(['doctor_id' => $other->id])->token_number);
        $this->assertSame(1, $this->book(['appointment_date' => today()->addDays(2)->toDateString()])->token_number);
        $this->assertSame(3, $this->book(['appointment_time' => '16:00'])->token_number);
    }

    public function test_booking_shows_the_token_and_opens_the_slip(): void
    {
        $response = $this->actingAs($this->reception)->post(route('appointments.store'), $this->payload() + ['patient_id' => $this->patient()->id]);
        $a = Appointment::query()->sole();
        $response->assertRedirect(route('appointments.show', $a))->assertSessionHas('print_token', true);
        $this->get(route('appointments.show', $a))->assertOk()->assertSee('id="token-slip"', false)->assertSee('Token 01');
        $this->get(route('appointments.show', $a))->assertDontSee('id="token-slip"', false);
    }

    public function test_rescheduling_keeps_the_token_for_a_time_change_and_renews_it_for_a_new_day_or_doctor(): void
    {
        $this->book(['appointment_time' => '09:00']);
        $a = $this->book();
        $put = fn (array $o) => $this->actingAs($this->reception)->put(route('appointments.update', $a), $this->payload($o))->assertSessionHasNoErrors();

        $put(['appointment_time' => '11:00']);
        $this->assertSame(2, $a->fresh()->token_number);

        $put(['appointment_date' => today()->addDays(3)->toDateString()]);
        $this->assertSame(1, $a->fresh()->token_number);

        $put([]); // Back to the first day: its old number is not handed out again.
        $this->assertSame(3, $a->fresh()->token_number);

        $put(['doctor_id' => $this->doctor()->id]);
        $this->assertSame(1, $a->fresh()->token_number);
    }

    public function test_cancelled_tokens_are_not_reused_or_printed(): void
    {
        $a = $this->book();
        app(AppointmentService::class)->changeStatus($a, AppointmentStatus::Cancelled, $this->reception, 'Asked to cancel');

        $this->assertSame(2, $this->book()->token_number);
        $this->actingAs($this->reception)->get(route('appointments.token', $a))->assertNotFound();
    }

    public function test_slip_uses_the_paper_width_and_leaves_out_private_details(): void
    {
        $patient = $this->patient(['phone' => '0300-1112223']);
        $a = app(AppointmentService::class)->create($this->payload() + ['patient_id' => $patient->id], $this->reception);
        $url = route('appointments.token', $a);

        $this->actingAs($this->reception)->get($url)->assertOk()
            ->assertSee('size: 80mm', false)->assertSee('width: 72mm', false)
            ->assertSee($patient->full_name)->assertSee($a->appointment_number)
            ->assertDontSee('0300-1112223')->assertDontSee('Private reason');

        settings()->set(['token_paper_width' => '58']);
        $this->get($url)->assertSee('size: 58mm', false)->assertSee('width: 48mm', false);

        $this->actingAs($this->labTech())->get($url)->assertForbidden();
    }

    public function test_migration_numbers_upcoming_appointments_that_have_no_token(): void
    {
        $first = $this->book(['appointment_time' => '12:00']);
        $second = $this->book(['appointment_time' => '09:00']);
        $past = $this->book();
        $past->forceFill(['appointment_date' => today()->subDay()])->save();

        $migration = require database_path('migrations/2026_12_23_000001_add_token_number_to_appointments.php');
        $migration->down();
        $this->assertSame(0, DB::table('document_sequences')->where('name', 'like', 'token-%')->count());
        $migration->up();

        $this->assertSame([1, 2, null], [$first->fresh()->token_number, $second->fresh()->token_number, $past->fresh()->token_number]);
        $this->assertSame(3, $this->book()->token_number);
    }
}

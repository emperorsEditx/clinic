<?php

namespace Tests\Feature;

use App\Models\Consultation;
use App\Models\Prescription;
use App\Models\User;
use App\Services\AppointmentService;
use App\Services\VisitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrescriptionDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->doctor = $this->doctor();
    }

    private function complete(array $data, bool $booked = false): Prescription
    {
        $patient = $this->patient();
        if ($booked) {
            $a = app(AppointmentService::class)->create(['patient_id' => $patient->id, 'doctor_id' => $this->doctor->id, 'appointment_date' => today()->toDateString(), 'appointment_time' => '10:00', 'appointment_type' => 'Review'], $this->doctor);
            $visit = app(VisitService::class)->checkIn($a, $this->doctor);
        } else {
            $visit = app(VisitService::class)->create($patient, ['doctor_id' => $this->doctor->id], $this->doctor);
        }
        $this->actingAs($this->doctor)->post(route('visits.consult', $visit));
        $c = Consultation::query()->latest('id')->first();
        $this->put(route('consultations.update', $c), $data + ['action' => 'complete', 'diagnosis' => 'Sample diagnosis', 'items' => [$this->item()]])
            ->assertRedirect(route('consultations.show', $c));

        return Prescription::query()->latest('id')->first();
    }

    private function html(Prescription $rx): string
    {
        return view('pdf.prescription', ['rx' => $rx->fresh(), 'branding' => settings()->all() + ['logo_data_uri' => null]])->render();
    }

    public function test_completing_a_consultation_opens_the_prescription_once(): void
    {
        $rx = $this->complete([]);
        $page = route('consultations.show', $rx->consultation_id);
        $this->get($page)->assertSee("Prescription {$rx->prescription_number} is ready");
        $this->get($page)->assertDontSee('is ready');
        $this->get(route('prescriptions.pdf', $rx))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_document_carries_the_consultation_but_never_private_notes(): void
    {
        $rx = $this->complete([
            'symptoms' => 'Sample symptom', 'clinical_observations' => 'Sample finding', 'doctor_notes' => 'Private remark',
            'vitals' => ['systolic_bp' => 121, 'diastolic_bp' => 79, 'weight' => 64], 'lab_tests' => [['test_name' => 'Sample test', 'priority' => 'routine']],
            'follow_up_date' => today()->addWeek()->toDateString(),
        ], booked: true);
        $html = $this->html($rx);

        foreach (['Token No.', '121/79 mmHg', '64 kg', 'Sample symptom', 'Sample finding', 'Sample test', 'Sample diagnosis', 'Test Medicine A', fmt_date(today()->addWeek())] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Private remark', $html);
    }

    public function test_walk_in_without_vitals_has_no_token_and_a_long_list_still_renders(): void
    {
        $rx = $this->complete(['items' => array_map(fn (int $i) => $this->item(['medicine_name' => "Medicine $i"]), range(1, 30))]);

        $this->assertStringNotContainsString('Token No.', $this->html($rx));
        $this->assertStringContainsString('Medicine 30', $this->html($rx));
        $this->get(route('prescriptions.pdf', $rx))->assertOk();
    }
}

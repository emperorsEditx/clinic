<?php

namespace Database\Seeders;

use App\Enums\AppointmentStatus;
use App\Enums\LabRequestStatus;
use App\Models\Appointment;
use App\Models\ClinicSetting;
use App\Models\Consultation;
use App\Models\LaboratoryRequest;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Services\AppointmentService;
use App\Services\ConsultationService;
use App\Services\LaboratoryService;
use App\Services\MedicalHistoryService;
use App\Services\MedicationService;
use App\Services\PatientService;
use App\Services\VisitService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Demo data only: `php artisan db:seed --class=DemoSeeder`, on a separate database (see README).
 *
 * Every record is created through the real services, with the clock moved back for past days, so
 * numbering, tokens, medication courses, follow-ups and audit logs look like two months of real use.
 * All people are invented and phone numbers are placeholders. Medicines and complaints are sample
 * content, not clinical recommendations.
 */
class DemoSeeder extends Seeder
{
    /** Marks demo patients, so a second run is recognised and real patients are never mixed with demo ones. */
    public const MARKER = 'Demo record: invented patient.';

    private const PAST_CONSULTATIONS = 60;

    /** Even positions are women, odd positions are men. */
    private const NAMES = [
        'Amna Siddiqui', 'Hamza Qureshi', 'Fatima Noor', 'Imran Shah', 'Hina Aslam', 'Kashif Mehmood', 'Saima Iqbal', 'Naveed Akhtar',
        'Rabia Hussain', 'Tariq Javed', 'Zainab Farooq', 'Faisal Raza', 'Maryam Yousaf', 'Adnan Butt', 'Nadia Rehman', 'Waqas Anwar',
        'Sadia Karim', 'Shahid Latif', 'Bushra Nawaz', 'Junaid Ashraf', 'Iqra Saleem', 'Asif Chaudhry', 'Mehwish Rafiq', 'Rizwan Haider',
        'Uzma Khalid', 'Salman Dar', 'Kiran Abbas', 'Yasir Mirza', 'Farah Sheikh', 'Omar Baig', 'Shazia Bano', 'Danish Awan',
        'Anum Zafar', 'Arslan Gill', 'Lubna Hameed', 'Zeeshan Ali', 'Noreen Akram', 'Babar Nadeem', 'Sana Waheed', 'Fahad Bhatti',
    ];

    private const AREAS = ['Model Town', 'Satellite Town', 'Civil Lines', 'Garden Colony', 'Canal View', 'Johar Block'];

    /** Complaints that bring a patient back with the same diagnosis. */
    private const CHRONIC = [3, 4, 5, 6, 11];

    /** @var array<string, User> */
    private array $staff = [];

    private int $doctorTurn = 0;

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder creates accounts with a known password and must not run in production.');
        }

        $this->call(DatabaseSeeder::class);

        if (Patient::withTrashed()->where('notes', self::MARKER)->exists()) {
            $this->command?->info('Demo data is already present. Nothing was added.');

            return;
        }
        if (Patient::withTrashed()->exists()) {
            throw new RuntimeException('This database already has patients. Demo records cannot be removed later, so use a separate database (see "Demo data" in README.md).');
        }

        config(['queue.default' => 'sync']); // Notifications appear without a queue worker.
        $this->clinicSettings();

        $clock = Carbon::getTestNow();
        $now = now()->toImmutable();
        try {
            DB::transaction(function () use ($now) {
                $this->staff();
                $this->medicines();
                $patients = $this->patients($now);
                $this->history($patients, $now);
                $this->today($patients, $now);
                $this->upcoming($patients, $now);
                Carbon::setTestNow($now);
                app(MedicationService::class)->completeExpiredCourses();
            });
        } finally {
            Carbon::setTestNow($clock);
            Auth::forgetUser();
        }

        $this->command?->info('Demo data is ready. Sign in as doctor@clinic.test, reception@clinic.test, lab@clinic.test or admin@clinic.test with the password "password".');
    }

    private function clinicSettings(): void
    {
        if (app()->runningUnitTests() || ClinicSetting::query()->exists()) {
            return;
        }
        settings()->set([
            'clinic_address' => '12 Sample Road, Demo City',
            'clinic_phone' => '000-0000000',
            'timezone' => 'Asia/Karachi',
        ]);
        config(['app.timezone' => 'Asia/Karachi']);
        date_default_timezone_set('Asia/Karachi');
    }

    private function staff(): void
    {
        $this->staff = [
            'admin' => $this->user('admin@clinic.test', 'Clinic Admin', 'admin'),
            'doctor' => $this->user('doctor@clinic.test', 'Dr. Sara Ahmed', 'doctor', ['specialization' => 'Family Medicine', 'qualifications' => 'MBBS, FCPS', 'registration_number' => 'DEMO-001']),
            'doctor2' => $this->user('doctor2@clinic.test', 'Dr. Bilal Khan', 'doctor', ['specialization' => 'Internal Medicine', 'qualifications' => 'MBBS, MRCP', 'registration_number' => 'DEMO-002']),
            'doctor3' => $this->user('doctor3@clinic.test', 'Dr. Mariam Yousuf', 'doctor', ['specialization' => 'General Medicine', 'qualifications' => 'MBBS', 'registration_number' => 'DEMO-003']),
            'reception' => $this->user('reception@clinic.test', 'Ayesha Malik', 'receptionist'),
            'lab' => $this->user('lab@clinic.test', 'Usman Tariq', 'labTechnician'),
        ];
    }

    private function user(string $email, string $name, string $state, array $extra = []): User
    {
        return User::query()->where('email', $email)->first()
            ?? User::factory()->{$state}()->create(['email' => $email, 'name' => $name, 'password' => 'password', 'phone' => '0300-0000000'] + $extra);
    }

    private function medicines(): void
    {
        foreach ([
            ['Paracetamol', 'Paracetamol', 'Tablet', '500 mg'], ['Amoxicillin', 'Amoxicillin', 'Capsule', '500 mg'],
            ['Omeprazole', 'Omeprazole', 'Capsule', '20 mg'], ['Cetirizine', 'Cetirizine', 'Tablet', '10 mg'],
            ['Metformin', 'Metformin', 'Tablet', '500 mg'], ['Amlodipine', 'Amlodipine', 'Tablet', '5 mg'],
            ['Ibuprofen', 'Ibuprofen', 'Tablet', '400 mg'], ['ORS', 'Oral Rehydration Salts', 'Sachet', null],
            ['Salbutamol', 'Salbutamol', 'Inhaler', '100 mcg'], ['Azithromycin', 'Azithromycin', 'Tablet', '500 mg'],
            ['Nitrofurantoin', 'Nitrofurantoin', 'Capsule', '100 mg'], ['Ferrous Sulfate', 'Ferrous Sulfate', 'Tablet', '200 mg'],
        ] as [$name, $generic, $form, $strength]) {
            Medicine::query()->firstOrCreate(
                ['name' => $name, 'strength' => $strength, 'form' => $form],
                ['generic_name' => $generic, 'default_route' => $form === 'Inhaler' ? 'Inhalation' : 'Oral', 'is_active' => true],
            );
        }
    }

    /** @return list<Patient> */
    private function patients(CarbonImmutable $now): array
    {
        $register = app(PatientService::class);
        $history = app(MedicalHistoryService::class);
        $groups = config('clinic.blood_groups');
        $this->at($now->subDays(64)->setTime(9, 0), 'reception');

        $patients = [];
        foreach (self::NAMES as $i => $name) {
            $age = 21 + ($i * 13) % 50;
            $patients[] = $register->register([
                'full_name' => $name,
                'gender' => $i % 2 ? 'male' : 'female',
                'date_of_birth' => $i % 3 ? $now->subYears($age)->subDays($i * 7)->toDateString() : null,
                'age' => $i % 3 ? null : $age,
                'phone' => sprintf('0300-00000%02d', $i + 1),
                'address' => sprintf('House %d, %s, Demo City', 10 + $i, self::AREAS[$i % count(self::AREAS)]),
                'blood_group' => $groups[$i % count($groups)],
                'notes' => self::MARKER,
            ], $this->staff['reception'], true);
        }

        $this->actAs('doctor');
        foreach ([[3, 'Penicillin', 'drug', 'severe', 'Rash and swelling'], [5, 'Aspirin', 'drug', 'moderate', 'Stomach pain'], [6, 'House dust', 'environmental', 'mild', 'Sneezing'], [13, 'Peanuts', 'food', 'moderate', 'Hives'], [27, 'Penicillin', 'drug', 'mild', 'Rash']] as [$i, $allergen, $type, $severity, $reaction]) {
            $history->add($patients[$i], 'allergy', ['allergen' => $allergen, 'allergy_type' => $type, 'severity' => $severity, 'reaction' => $reaction, 'status' => 'active'], $this->staff['doctor']);
        }
        foreach ($patients as $i => $patient) {
            $condition = [3 => 'Hypertension', 4 => 'Type 2 diabetes', 6 => 'Asthma'][$i % 12] ?? null;
            if ($condition) {
                $history->add($patient, 'condition', ['category' => 'condition', 'name' => $condition, 'status' => 'current'], $this->staff['doctor']);
            }
        }
        $history->add($patients[8], 'condition', ['category' => 'surgery', 'name' => 'Appendectomy', 'status' => 'historical', 'onset_date' => $now->subYears(6)->toDateString()], $this->staff['doctor']);
        $history->add($patients[4], 'condition', ['category' => 'family_history', 'name' => 'Type 2 diabetes', 'status' => 'current', 'relation' => 'Father'], $this->staff['doctor']);

        return $patients;
    }

    /** Two months of finished days: booked appointments, walk-ins, a few cancellations and missed appointments. */
    private function history(array $patients, CarbonImmutable $now): void
    {
        $perDay = [];
        for ($n = 0; $n < self::PAST_CONSULTATIONS; $n++) {
            // Spread evenly from 60 days ago to yesterday.
            $daysAgo = 60 - intdiv($n * 60, self::PAST_CONSULTATIONS);
            $perDay[$daysAgo][] = $n;
        }

        foreach ($perDay as $daysAgo => $numbers) {
            $day = $now->subDays($daysAgo);
            foreach ($numbers as $slot => $n) {
                $first = $n < 35;
                $i = $first ? $n : ($n - 35) + 3;
                $case = $i % 12;
                if (! $first && ! in_array($case, self::CHRONIC, true)) {
                    $case = [0 => 2, 1 => 0, 2 => 9, 7 => 8, 8 => 1, 9 => 0, 10 => 2][$case];
                }
                $doctor = $this->nextDoctor();
                $at = $day->setTime(10 + ($n % 5), ($n % 4) * 15);

                if ($n % 3 === 2) {
                    $this->at($at, 'reception');
                    $visit = app(VisitService::class)->create($patients[$i], ['doctor_id' => $this->staff[$doctor]->id, 'visit_type' => $first ? 'walk_in' : 'follow_up', 'chief_complaint' => $this->complaint($case)['reason']], $this->staff['reception']);
                } else {
                    $appointment = $this->book($patients[$i], $doctor, $at, $day->subDay()->setTime(16, $n % 60), $this->complaint($case)['reason'], $first ? 0 : 1);
                    $visit = $this->checkIn($appointment, $at->subMinutes(10));
                }
                $consultation = $this->consult($visit, $doctor, $case, $at->addMinutes(5), $n, $daysAgo === 5 ? 5 : null); // one follow-up due today
                $this->laboratory($consultation, $at, $now);
            }

            if ($daysAgo % 7 === 0) {
                $i = 20 + intdiv($daysAgo, 7);
                $missed = $this->book($patients[$i], 'doctor2', $day->setTime(15, 30), $day->subDays(2)->setTime(12, 0), 'General check-up');
                $this->at($day->setTime(16, 0), 'reception');
                $cancelled = $daysAgo % 14 === 0;
                app(AppointmentService::class)->changeStatus($missed, $cancelled ? AppointmentStatus::Cancelled : AppointmentStatus::NoShow, $this->staff['reception'], $cancelled ? 'Patient asked to cancel' : null);
            }
        }
    }

    /** Today's queue: finished patients, one with the doctor, some waiting and some still expected. */
    private function today(array $patients, CarbonImmutable $now): void
    {
        $plan = [
            // patient, doctor, state, minutes ago (arrival)
            [35, 'doctor', 'done', 170], [36, 'doctor', 'done', 140], [37, 'doctor', 'with_doctor', 35], [38, 'doctor', 'waiting', 25], [0, 'doctor', 'expected', 0],
            [39, 'doctor2', 'done', 120], [1, 'doctor2', 'waiting', 20], [2, 'doctor2', 'confirmed', 0],
            [7, 'doctor3', 'waiting', 15], [9, 'doctor3', 'expected', 0],
        ];

        $slots = $booked = [];
        foreach ($plan as $k => [$i, $doctor]) {
            $slots[$doctor] = ($slots[$doctor] ?? 0) + 1;
            $time = $now->setTime(10, 0)->addMinutes(30 * ($slots[$doctor] - 1));
            $booked[$k] = $this->book($patients[$i], $doctor, $time, $now->subDay()->setTime(17, $k), $this->complaint($i % 12)['reason']);
        }

        $dayStart = $now->startOfDay()->addMinute();
        foreach ($plan as $k => [$i, $doctor, $state, $ago]) {
            $arrived = $now->subMinutes($ago)->max($dayStart);
            if ($state === 'confirmed') {
                $this->at($now, 'reception');
                app(AppointmentService::class)->changeStatus($booked[$k], AppointmentStatus::Confirmed, $this->staff['reception']);
            }
            if (in_array($state, ['done', 'with_doctor', 'waiting'], true)) {
                $visit = $this->checkIn($booked[$k], $arrived);
                if ($state === 'done') {
                    $this->consult($visit, $doctor, $i % 12, $arrived->addMinutes(12)->min($now), $k);
                } elseif ($state === 'with_doctor') {
                    $this->at($arrived->addMinutes(20)->min($now), $doctor);
                    app(ConsultationService::class)->start($visit, $this->staff[$doctor]);
                }
            }
        }

        // One walk-in without a token, next to the booked patients.
        $this->at($now->subMinutes(10)->max($dayStart), 'reception');
        app(VisitService::class)->create($patients[12], ['doctor_id' => $this->staff['doctor']->id, 'visit_type' => 'walk_in', 'chief_complaint' => 'Cough since yesterday'], $this->staff['reception']);
    }

    private function upcoming(array $patients, CarbonImmutable $now): void
    {
        $doctors = ['doctor', 'doctor2', 'doctor3'];
        for ($n = 0; $n < 15; $n++) {
            $day = $now->addDays(1 + intdiv($n, 2) % 7);
            $i = 13 + $n;
            $this->book($patients[$i], $doctors[$n % 3], $day->setTime(10 + $n % 6, 15 * ($n % 4)), $now, $this->complaint($i % 12)['reason'], $n % 2);
        }
    }

    private function book(Patient $patient, string $doctor, CarbonImmutable $for, CarbonImmutable $bookedAt, string $reason, int $type = 0): Appointment
    {
        $types = settings()->appointmentTypes();
        $this->at($bookedAt, 'reception');

        return app(AppointmentService::class)->create([
            'patient_id' => $patient->id,
            'doctor_id' => $this->staff[$doctor]->id,
            'appointment_date' => $for->toDateString(),
            'appointment_time' => $for->format('H:i'),
            'appointment_type' => $types[$type % count($types)],
            'reason' => $reason,
        ], $this->staff['reception']);
    }

    private function checkIn(Appointment $appointment, CarbonImmutable $at): Visit
    {
        $this->at($at, 'reception');

        return app(VisitService::class)->checkIn($appointment->fresh(), $this->staff['reception']);
    }

    private function consult(Visit $visit, string $doctor, int $case, CarbonImmutable $at, int $n, ?int $review = null): Consultation
    {
        $c = $this->complaint($case);
        $c['review'] = $review ?? $c['review'];
        $service = app(ConsultationService::class);
        $this->at($at, $doctor);
        $draft = $service->start($visit->fresh(), $this->staff[$doctor]);

        return $service->save($draft, [
            'symptoms' => $c['symptoms'],
            'clinical_observations' => $c['findings'],
            'diagnosis' => $c['diagnosis'],
            'treatment_plan' => $c['plan'],
            'follow_up_date' => $c['review'] ? $at->addDays($c['review'])->toDateString() : null,
            'follow_up_instructions' => $c['review'] ? 'Please bring this prescription with you.' : null,
            'general_instructions' => $c['advice'],
            'vitals' => [
                'systolic_bp' => ($case === 3 ? 148 : 114) + $n % 9,
                'diastolic_bp' => ($case === 3 ? 92 : 74) + $n % 6,
                'temperature' => in_array($case, [0, 7], true) ? 38.2 + ($n % 5) / 10 : 36.7 + ($n % 4) / 10,
                'pulse_rate' => 72 + $n % 18,
                'oxygen_saturation' => 97 + $n % 3,
                'weight' => 56 + ($n * 7) % 31,
            ],
            'items' => array_map(fn (array $m) => $this->item(...$m), $c['medicines']),
            'lab_tests' => array_map(fn (string $t) => ['test_name' => $t, 'priority' => $n % 6 === 0 ? 'urgent' : 'routine'], $c['tests']),
        ], $this->staff[$doctor], complete: true);
    }

    /** Older requests are finished. The most recent ones stop at different stages so that every status is visible. */
    private function laboratory(Consultation $consultation, CarbonImmutable $at, CarbonImmutable $now): void
    {
        $service = app(LaboratoryService::class);
        $age = (int) $at->startOfDay()->diffInDays($now->startOfDay());

        foreach ($consultation->laboratoryRequests()->orderBy('id')->get() as $k => $req) {
            /** @var LaboratoryRequest $req */
            $stage = match (true) {
                $age <= 3 => 0,
                $age <= 7 => 1 + $k % 2,
                $age <= 14 => 3,
                $age % 10 === 0 => 5,
                default => 4,
            };
            if ($stage === 5 && $k === 0) {
                $this->at($at->addHour(), 'lab');
                $service->changeStatus($req, LabRequestStatus::Cancelled, $this->staff['lab'], 'Test done at another laboratory');

                continue;
            }
            if ($stage >= 1) {
                $this->at($at->addHours(1), 'lab');
                $service->changeStatus($req, LabRequestStatus::SampleCollected, $this->staff['lab']);
            }
            if ($stage >= 2) {
                $this->at($at->addHours(2), 'lab');
                $service->changeStatus($req, LabRequestStatus::Processing, $this->staff['lab']);
            }
            if ($stage >= 3) {
                $this->at($at->addDay()->min($now), 'lab');
                $report = $service->upload($consultation->patient, $this->reportFile($req), ['report_date' => now()->toDateString(), 'result_summary' => 'Sample report for the demo.'], $this->staff['lab'], $req);
                if ($stage >= 4) {
                    $doctor = User::query()->findOrFail($consultation->doctor_id);
                    Carbon::setTestNow($at->addDays(2)->min($now));
                    Auth::setUser($doctor);
                    $service->review($report, $doctor, 'Seen. Discuss at the next visit.');
                }
            }
        }
    }

    private function reportFile(LaboratoryRequest $req): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'demo-lab');
        file_put_contents($path, Pdf::loadHTML('<h2>Sample laboratory report</h2><p>Test: '.e($req->test_name).'</p><p>Request: '.e($req->request_number).'</p><p>This file was generated for a demonstration. It contains no real results.</p>')->output());
        register_shutdown_function(static fn () => @unlink($path));

        return new UploadedFile($path, 'sample-report-'.$req->request_number.'.pdf', 'application/pdf', null, true);
    }

    private function item(string $name, string $dosage, string $frequency, string $timing, int $days, string $quantity): array
    {
        $m = Medicine::query()->where('name', $name)->firstOrFail();

        return [
            'medicine_id' => $m->id, 'medicine_name' => $m->name, 'generic_name' => $m->generic_name, 'strength' => $m->strength,
            'dosage' => $dosage, 'route' => $m->default_route, 'frequency' => $frequency, 'timing' => $timing, 'duration_days' => $days, 'quantity' => $quantity,
        ];
    }

    private function nextDoctor(): string
    {
        return ['doctor', 'doctor', 'doctor2', 'doctor3'][$this->doctorTurn++ % 4];
    }

    private function at(CarbonImmutable $time, string $who): void
    {
        Carbon::setTestNow($time);
        $this->actAs($who);
    }

    private function actAs(string $who): void
    {
        Auth::setUser($this->staff[$who]);
    }

    /** Sample content for the demo, not clinical guidance. */
    private function complaint(int $case): array
    {
        [$reason, $symptoms, $findings, $diagnosis, $plan, $medicines, $tests, $advice, $review] = [
            ['Fever and body aches', 'Fever for 2 days with body aches', 'Alert, throat clear, chest clear', 'Viral fever', 'Symptomatic care', [['Paracetamol', '1 tablet', 'Three times daily', 'After meals', 3, '9 tablets'], ['ORS', '1 sachet in 1 litre water', 'As needed', 'Any time', 3, '3 sachets']], ['Complete Blood Count (CBC)'], 'Rest and drink plenty of fluids.', 5],
            ['Loose motions', 'Loose motions and mild cramps since yesterday', 'Mild dehydration, abdomen soft', 'Acute gastroenteritis', 'Oral rehydration', [['ORS', '1 sachet in 1 litre water', 'As needed', 'Any time', 3, '6 sachets']], ['Stool Routine Examination'], 'Eat light food. Drink boiled water.', null],
            ['Sneezing and runny nose', 'Sneezing, itchy eyes and runny nose for 2 weeks', 'Pale nasal mucosa, chest clear', 'Allergic rhinitis', 'Antihistamine, avoid dust', [['Cetirizine', '1 tablet', 'Once daily', 'At bedtime', 10, '10 tablets']], [], 'Avoid dust and smoke.', null],
            ['Blood pressure check', 'Occasional headache, no chest pain', 'Heart sounds normal', 'Hypertension', 'Continue treatment, home readings', [['Amlodipine', '1 tablet', 'Once daily', 'Morning', 30, '30 tablets']], ['Renal Function Tests (RFT)', 'Lipid Profile'], 'Reduce salt. Walk 30 minutes a day.', 30],
            ['Diabetes review', 'Tiredness, thirst has improved', 'Feet normal, no ulcers', 'Type 2 diabetes mellitus', 'Continue treatment, diet advice', [['Metformin', '1 tablet', 'Twice daily', 'With meals', 30, '60 tablets']], ['HbA1c', 'Fasting Blood Glucose'], 'Avoid sugary drinks. Check feet daily.', 30],
            ['Heartburn', 'Burning in the chest after meals for 3 weeks', 'Mild epigastric tenderness', 'Gastro-oesophageal reflux disease', 'Acid suppression, diet changes', [['Omeprazole', '1 capsule', 'Once daily', 'Before meals', 14, '14 capsules']], [], 'Avoid late meals and spicy food.', 14],
            ['Wheezing at night', 'Wheeze and cough at night', 'Mild wheeze on both sides, speaks in full sentences', 'Mild asthma', 'Reliever inhaler, technique shown', [['Salbutamol', '2 puffs', 'As needed', 'Any time', 30, '1 inhaler']], ['Chest X-Ray'], 'Keep the inhaler with you. Avoid smoke.', 21],
            ['Sore throat', 'Painful swallowing and fever for 3 days', 'Red tonsils with exudate', 'Acute tonsillitis', 'Antibiotic course and pain relief', [['Amoxicillin', '1 capsule', 'Three times daily', 'After meals', 7, '21 capsules'], ['Paracetamol', '1 tablet', 'Three times daily', 'After meals', 3, '9 tablets']], [], 'Finish the full antibiotic course.', 7],
            ['Headache', 'Band-like headache in the evenings', 'Neurological examination normal', 'Tension-type headache', 'Pain relief, sleep advice', [['Paracetamol', '1 tablet', 'As needed', 'After meals', 5, '10 tablets']], [], 'Take regular breaks from screens.', null],
            ['Lower back pain', 'Lower back pain after lifting', 'Muscle spasm, straight leg raise normal', 'Mechanical low back pain', 'Pain relief, stay active', [['Ibuprofen', '1 tablet', 'Three times daily', 'After meals', 5, '15 tablets'], ['Omeprazole', '1 capsule', 'Once daily', 'Before meals', 5, '5 capsules']], [], 'Avoid heavy lifting for 2 weeks.', null],
            ['Burning urination', 'Burning and frequent urination for 2 days', 'No flank tenderness', 'Urinary tract infection', 'Antibiotic course', [['Nitrofurantoin', '1 capsule', 'Twice daily', 'With meals', 5, '10 capsules']], ['Urine Routine Examination'], 'Drink plenty of water.', 7],
            ['Tiredness', 'Tiredness and pale skin for 2 months', 'Pale conjunctiva', 'Iron deficiency anaemia', 'Iron replacement', [['Ferrous Sulfate', '1 tablet', 'Once daily', 'Empty stomach', 30, '30 tablets']], ['Complete Blood Count (CBC)', 'Serum Ferritin'], 'Do not take with tea or milk.', 30],
        ][$case];

        return compact('reason', 'symptoms', 'findings', 'diagnosis', 'plan', 'medicines', 'tests', 'advice', 'review');
    }
}

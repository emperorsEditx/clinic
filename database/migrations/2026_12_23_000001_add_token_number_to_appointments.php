<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            // Queue number per doctor and day, in booking order. Null only for appointments that predate tokens.
            $table->unsignedInteger('token_number')->nullable()->after('appointment_number');
            $table->unique(['doctor_id', 'appointment_date', 'token_number'], 'appointments_daily_token_unique');
        });

        $this->numberUpcomingAppointments();
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropUnique('appointments_daily_token_unique');
            $table->dropColumn('token_number');
        });
        DB::table('document_sequences')->where('name', 'like', 'token-%')->delete();
    }

    /** Open appointments from today onwards get tokens in the order they were booked. */
    private function numberUpcomingAppointments(): void
    {
        $counters = [];
        DB::table('appointments')
            ->whereDate('appointment_date', '>=', now()->toDateString())
            ->whereIn('status', ['scheduled', 'confirmed', 'checked_in'])
            ->orderBy('id')
            ->get(['id', 'doctor_id', 'appointment_date'])
            ->each(function (object $a) use (&$counters) {
                $day = substr((string) $a->appointment_date, 0, 10);
                $token = $counters[$a->doctor_id][$day] = ($counters[$a->doctor_id][$day] ?? 0) + 1;
                DB::table('appointments')->where('id', $a->id)->update(['token_number' => $token]);
            });

        foreach ($counters as $doctorId => $days) {
            foreach ($days as $day => $last) {
                DB::table('document_sequences')->insert([
                    'name' => 'token-'.$doctorId, 'period' => $day, 'last_value' => $last,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }
};

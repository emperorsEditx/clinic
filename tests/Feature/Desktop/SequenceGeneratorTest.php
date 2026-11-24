<?php

namespace Tests\Feature\Desktop;

use App\Services\SequenceGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class SequenceGeneratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_counter_starts_at_one_and_increments(): void
    {
        $gen = app(SequenceGenerator::class);

        $this->assertSame([1, 2, 3], [$gen->next('rx', '2026'), $gen->next('rx', '2026'), $gen->next('rx', '2026')]);
        $this->assertSame(1, DB::table('document_sequences')->where('name', 'rx')->count());
    }

    public function test_names_and_periods_are_independent(): void
    {
        $gen = app(SequenceGenerator::class);

        $gen->next('rx', '2026');
        $gen->next('rx', '2026');

        $this->assertSame(1, $gen->next('rx', '2027'));
        $this->assertSame(1, $gen->next('lab', '2026'));
        $this->assertSame(3, $gen->next('rx', '2026'));
    }

    public function test_number_is_rolled_back_with_the_callers_transaction(): void
    {
        $gen = app(SequenceGenerator::class);
        $gen->next('visit');

        try {
            DB::transaction(function () use ($gen) {
                $gen->next('visit');
                throw new RuntimeException('save failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(2, $gen->next('visit'));
    }

    public function test_code_is_zero_padded_with_year(): void
    {
        $this->travelTo('2026-03-01');

        $this->assertSame('RX-2026-000001', app(SequenceGenerator::class)->code('prescription', 'RX'));
    }
}

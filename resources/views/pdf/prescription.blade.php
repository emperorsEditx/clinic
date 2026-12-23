@php
    $c = $rx->consultation;
    $v = $c?->vitals;
    $visit = $rx->visit;
    $token = $visit?->appointment?->tokenLabel();
    // Unrecorded vitals keep an empty line so they can be filled in by hand.
    $vitals = [
        'B.P.' => $v?->bloodPressure(),
        'Pulse' => $v?->pulse_rate ? $v->pulse_rate.' bpm' : null,
        'Temp.' => $v?->temperature ? $v->temperature.' °C' : null,
        'Weight' => $v?->weight ? (float) $v->weight.' kg' : null,
        'SpO2' => $v?->oxygen_saturation ? $v->oxygen_saturation.' %' : null,
    ];
    // The left column stays on the first page, so long text is shortened to what fits. The full text is in the record.
    $notes = array_filter([
        'Symptoms' => Str::limit(Str::squish((string) $c?->symptoms), 200),
        'Findings' => Str::limit(Str::squish((string) $c?->clinical_observations), 200),
    ]);
    $tests = $c?->laboratoryRequests->where('status', '!=', App\Enums\LabRequestStatus::Cancelled)->pluck('test_name') ?? collect();
    $shownTests = $tests->take(7);
@endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>{{ $rx->prescription_number }}</title>@include('pdf._styles')
<style>
    .band { width: 100%; border-bottom: 1px solid #334155; }
    .band td { padding: 6px 0; vertical-align: middle; }
    .doctor { font-size: 14px; font-weight: bold; }
    .token { border: 1px solid #334155; padding: 3px 14px; font-size: 14px; font-weight: bold; }
    .patient { width: 100%; border-bottom: 1px solid #334155; }
    .patient td { padding: 3px 8px 3px 0; vertical-align: top; }
    .patient .k { color: #64748b; font-size: 9px; }
    /* The right column is in normal flow so that a long medicine list continues on the next page. */
    .body { position: relative; }
    .side { position: absolute; top: 0; left: 0; width: 158px; padding-top: 8px; }
    .main { margin-left: 172px; border-left: 1px solid #334155; padding: 8px 0 12px 14px; min-height: 610px; }
    .side-title { text-align: center; font-weight: bold; font-size: 10.5px; margin-bottom: 5px; }
    .side-block { border-bottom: 1px solid #cbd5e1; padding-bottom: 10px; margin-bottom: 9px; }
    .side-block.last { border-bottom: 0; }
    .vitals { width: 100%; border-collapse: collapse; }
    .vitals td { padding: 4px 0; }
    .vitals .line { border-bottom: 1px solid #94a3b8; width: 98px; font-weight: bold; }
    .diagnosis { border-bottom: 1px solid #cbd5e1; padding-bottom: 7px; }
    .rx-symbol { font-size: 22px; font-weight: bold; color: #1b7a73; line-height: 1.2; margin-top: 6px; }
    .closing { width: 100%; border-top: 1px solid #334155; page-break-inside: avoid; }
    .closing td { vertical-align: bottom; }
    .page-no:after { content: counter(page); }
</style>
</head>
<body>
    <div class="footer">
        <table style="width:100%"><tr>
            <td style="width: 48%">{{ $branding['prescription_footer'] ?: 'This prescription is valid only with the prescribing doctor’s signature.' }}</td>
            <td class="right">{{ Str::limit($rx->patient->full_name, 30) }} · {{ $rx->patient->patient_code }} · {{ $rx->prescription_number }}{{ $rx->version > 1 ? ' · v'.$rx->version : '' }} · Page <span class="page-no"></span></td>
        </tr></table>
    </div>

    @include('pdf._header', ['docTitle' => 'Prescription', 'docSubtitle' => $rx->prescription_number.($rx->version > 1 ? ' (version '.$rx->version.')' : ''), 'docMeta' => array_filter([
        'Date: '.fmt_date($rx->prescription_date),
        'Printed: '.fmt_datetime(now()),
        $rx->repeatOf ? 'Repeat of '.$rx->repeatOf->prescription_number : null,
        $rx->previousVersion ? 'Amends '.$rx->previousVersion->prescription_number : null,
    ])])

    @if ($branding['prescription_header'])<p class="small pre" style="margin-bottom: 4px">{{ $branding['prescription_header'] }}</p>@endif

    <table class="band" cellspacing="0"><tr>
        <td>
            <p class="doctor">{{ $rx->doctor->displayName() }}</p>
            @php $quals = collect([$rx->doctor->qualifications, $rx->doctor->specialization])->filter()->implode(', '); @endphp
            @if ($quals)<p class="small">{{ $quals }}</p>@elseif ($branding['doctor_info'])<p class="small pre">{{ $branding['doctor_info'] }}</p>@endif
            @if ($rx->doctor->registration_number)<p class="small muted">Reg. No. {{ $rx->doctor->registration_number }}</p>@endif
        </td>
        @if ($token)<td class="right" style="width: 160px"><span class="muted">Token No.</span>&nbsp; <span class="token">{{ $token }}</span></td>@endif
    </tr></table>

    <table class="patient" cellspacing="0">
        <tr>
            <td style="width: 34%"><span class="k">Patient</span><br><strong>{{ $rx->patient->full_name }}</strong></td>
            <td style="width: 20%"><span class="k">Age / Gender</span><br>{{ $rx->patient->currentAge() ?? '—' }} / {{ $rx->patient->gender?->label() ?? '—' }}</td>
            <td style="width: 22%"><span class="k">Mobile</span><br>{{ $rx->patient->phone ?: '—' }}</td>
            <td style="width: 24%"><span class="k">Patient ID</span><br>{{ $rx->patient->patient_code }}</td>
        </tr>
        <tr>
            <td colspan="2"><span class="k">Address</span><br>{{ $rx->patient->address ? Str::limit(Str::squish($rx->patient->address), 120) : '—' }}</td>
            <td><span class="k">Visit type</span><br>{{ $visit?->visitTypeLabel() ?? '—' }}</td>
            <td><span class="k">Visit No.</span><br>{{ $visit?->visit_number ?? '—' }}</td>
        </tr>
    </table>

    <div class="body">
        <div class="side">
            <div class="side-block">
                <p class="side-title">Vital Signs</p>
                <table class="vitals">
                    @foreach ($vitals as $label => $value)<tr><td>{{ $label }}</td><td class="line">{{ $value }}&nbsp;</td></tr>@endforeach
                </table>
            </div>
            <div class="side-block">
                <p class="side-title">Clinical Notes</p>
                @forelse ($notes as $label => $text)
                    <p class="small" style="margin-bottom: 4px"><span class="muted">{{ $label }}:</span> {{ $text }}</p>
                @empty
                    <p>&nbsp;</p>
                @endforelse
            </div>
            <div class="side-block last">
                <p class="side-title">Investigation</p>
                @foreach ($shownTests as $test)<p class="small">• {{ Str::limit($test, 45) }}</p>@endforeach
                @if ($tests->count() > $shownTests->count())<p class="small muted">and {{ $tests->count() - $shownTests->count() }} more</p>@endif
            </div>
        </div>

        <div class="main">
            <p class="diagnosis"><span class="muted">Diagnosis:</span> <strong>{{ $c?->diagnosis }}</strong></p>
            <p class="rx-symbol">&#8478;</p>
            <table class="grid" style="margin-top: 2px">
                <thead><tr><th style="width: 14px">#</th><th>Medicine</th><th>Dosage</th><th>Frequency</th><th>Duration</th><th>Qty</th></tr></thead>
                <tbody>
                @foreach ($rx->items as $i)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td><strong>{{ $i->medicine_name }}</strong> {{ $i->strength }}
                            @php $sub = array_filter([strcasecmp((string) $i->generic_name, $i->medicine_name) !== 0 ? $i->generic_name : null, $i->route]); @endphp
                            @if ($sub)<br><span class="small muted">{{ implode(' · ', $sub) }}</span>@endif
                            @if ($i->instructions)<br><span class="small"><em>{{ $i->instructions }}</em></span>@endif
                        </td>
                        <td>{{ $i->dosage }}</td>
                        <td>{{ $i->frequency }}@if($i->timing)<br><span class="small muted">{{ $i->timing }}</span>@endif</td>
                        <td>{{ $i->duration_days }} day{{ $i->duration_days == 1 ? '' : 's' }}</td>
                        <td>{{ $i->quantity ?? '—' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>

            @if ($rx->general_instructions)
                <div class="section"><p class="section-title">Instructions</p><p class="pre">{{ $rx->general_instructions }}</p></div>
            @endif
            @if ($rx->notes)
                <div class="section"><p class="section-title">Notes</p><p class="pre">{{ $rx->notes }}</p></div>
            @endif
        </div>
    </div>

    <table class="closing" cellspacing="0"><tr>
        <td style="width: 58%; padding-top: 34px">
            <p><strong>Next visit on:</strong> @if ($c?->follow_up_date){{ fmt_date($c->follow_up_date) }}@else ____________________ @endif</p>
            @if ($c?->follow_up_date && $c->follow_up_instructions)<p class="small muted">{{ Str::limit($c->follow_up_instructions, 160) }}</p>@endif
        </td>
        <td style="width: 42%; padding-top: 34px; text-align: center">
            <p style="border-top: 1px solid #334155; padding-top: 4px">{{ $rx->doctor->displayName() }}</p>
            <p class="small muted">Doctor sign &amp; stamp</p>
        </td>
    </tr></table>
</body></html>

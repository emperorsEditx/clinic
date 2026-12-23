{{-- Token slip for a thermal roll. Standalone page: no app CSS, black only (thermal heads print grey as blurred dots). --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Token {{ $a->tokenLabel() }} · {{ $a->appointment_number }}</title>
    <style id="page-size">@page { size: {{ $paper }}mm 120mm; margin: 0; }</style>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { background: #fff; color: #000; font-family: Arial, Helvetica, sans-serif; font-size: {{ $paper === 58 ? 11 : 13 }}px; line-height: 1.35; }
        .slip { width: {{ $printable }}mm; margin: 0 auto; padding: 3mm 0 5mm; text-align: center; overflow-wrap: anywhere; }
        .logo { display: block; margin: 0 auto 1.5mm; max-width: 60%; max-height: 14mm; filter: grayscale(1) contrast(1.6); }
        .clinic { font-size: 1.25em; font-weight: 700; }
        .rule { border-top: 1px dashed #000; margin: 2.5mm 0; }
        .label { font-weight: 700; letter-spacing: .08em; }
        .token { font-size: {{ $paper === 58 ? 58 : 76 }}px; font-weight: 700; line-height: 1.05; }
        .doctor { font-size: 1.15em; font-weight: 700; }
        table { width: 100%; border-collapse: collapse; text-align: left; }
        td { padding: .4mm 0; vertical-align: top; }
        td:first-child { width: 32%; }
        td:last-child { font-weight: 700; }
        .bar { display: flex; justify-content: center; gap: 8px; padding: 10px; border-bottom: 1px solid #ccc; }
        .bar button { padding: 6px 14px; font: inherit; cursor: pointer; }
        .framed .bar { display: none; }
        @media print { .bar { display: none; } }
    </style>
</head>
<body>
<div class="bar"><button type="button" onclick="window.close()">Close</button><button type="button" onclick="window.print()">Print</button></div>
<main class="slip">
    <img class="logo" src="{{ settings()->logoDataUri() }}" alt="">
    <p class="clinic">{{ settings('clinic_name') }}</p>
    @if (settings('clinic_address'))<p>{{ settings('clinic_address') }}</p>@endif
    @if (settings('clinic_phone'))<p>{{ settings('clinic_phone') }}</p>@endif
    <div class="rule"></div>
    <p class="label">TOKEN NO.</p>
    <p class="token">{{ $a->tokenLabel() }}</p>
    <p class="doctor">{{ $a->doctor->displayName() }}</p>
    @if ($a->doctor->specialization)<p>{{ $a->doctor->specialization }}</p>@endif
    <div class="rule"></div>
    <table>
        <tr><td>Date</td><td>{{ fmt_date($a->appointment_date) }}</td></tr>
        <tr><td>Time</td><td>{{ fmt_time($a->scheduledAt()) }}</td></tr>
        <tr><td>Patient</td><td>{{ $a->patient->full_name }}</td></tr>
        <tr><td>ID</td><td>{{ $a->patient->patient_code }}</td></tr>
        <tr><td>Appt.</td><td>{{ $a->appointment_number }}</td></tr>
    </table>
    @if (settings('token_footer'))<div class="rule"></div><p>{{ settings('token_footer') }}</p>@endif
</main>
<script>
    if (window.self !== window.top) document.documentElement.classList.add('framed');
    window.addEventListener('load', () => {
        // Cut the page to the slip's real length so the printer does not feed blank paper.
        const mm = Math.ceil(document.querySelector('.slip').getBoundingClientRect().height * 25.4 / 96) + 2;
        document.getElementById('page-size').textContent = `@page { size: {{ $paper }}mm ${Math.max(mm, {{ $paper }} + 1)}mm; margin: 0; }`;
        @if ($autoPrint) setTimeout(() => window.print(), 300); @endif
    });
</script>
</body>
</html>

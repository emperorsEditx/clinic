@php
    $logo = settings()->logoUrl();
    $hasCustomLogo = settings()->hasCustomLogo();
    $zones = collect(timezone_identifiers_list())->mapWithKeys(fn ($z) => [$z => $z]);
@endphp
<x-layouts.app title="Settings">
    <x-page-header title="Clinic settings" subtitle="Branding and defaults used across the application and on every printed document." />

    <form method="POST" action="{{ route('settings.update') }}" enctype="multipart/form-data" class="max-w-5xl space-y-6"
          x-data="{ prefix: @js(old('patient_id_prefix', $s['patient_id_prefix'])), format: @js(old('patient_id_format', $s['patient_id_format'])), pad: {{ (int) old('patient_id_padding', $s['patient_id_padding']) }},
                   get preview() { let f = this.format.includes('{SEQ}') ? this.format : this.format + '-{SEQ}'; return f.replace('{PREFIX}', this.prefix).replace('{YEAR}', '{{ now()->format('Y') }}').replace('{YY}', '{{ now()->format('y') }}').replace('{MONTH}', '{{ now()->format('m') }}').replace('{SEQ}', '1'.padStart(this.pad || 1, '0')); } }">
        @csrf @method('PUT')

        <section class="card">
            <div class="card-header"><h2 class="card-title">Clinic information</h2></div>
            <div class="card-body grid grid-cols-1 gap-5 md:grid-cols-2">
                <x-field name="clinic_name" label="Clinic name" required :value="$s['clinic_name']" />
                <x-field name="clinic_registration_number" label="Registration number" :value="$s['clinic_registration_number']" />
                <x-field class="md:col-span-2" name="clinic_address" label="Address" type="textarea" rows="2" :value="$s['clinic_address']" />
                <x-field name="clinic_phone" label="Contact number" :value="$s['clinic_phone']" />
                <x-field name="clinic_email" label="Email" type="email" :value="$s['clinic_email']" />
                <x-field name="clinic_website" label="Website" type="url" :value="$s['clinic_website']" placeholder="https://" />
                <div>
                    <label class="label" for="clinic_logo">Logo</label>
                    <div class="flex items-center gap-3">
                        @if ($logo)<img src="{{ $logo }}" alt="Current logo" class="size-12 rounded border border-slate-200 object-contain">@endif
                        <input id="clinic_logo" type="file" name="clinic_logo" accept="image/png,image/jpeg" class="block w-full text-[13px] text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-[13px] file:font-medium file:text-brand-700">
                    </div>
                    <p class="help">PNG or JPG, up to 1 MB.</p>
                    @error('clinic_logo')<p class="error">{{ $message }}</p>@enderror
                    @if ($hasCustomLogo)<label class="mt-2 flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" name="remove_logo" value="1" class="rounded border-slate-300"> Remove current logo</label>@endif
                </div>
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2 class="card-title">Prescription &amp; documents</h2></div>
            <div class="card-body grid grid-cols-1 gap-5 md:grid-cols-2">
                <x-field class="md:col-span-2" name="doctor_info" label="Default doctor information" type="textarea" rows="2" :value="$s['doctor_info']" help="Shown on prescriptions when the prescribing doctor has no qualifications recorded." />
                <x-field name="prescription_header" label="Prescription header text" type="textarea" rows="3" :value="$s['prescription_header']" />
                <x-field name="prescription_footer" label="Prescription footer text" type="textarea" rows="3" :value="$s['prescription_footer']" />
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2 class="card-title">Patient ID format</h2></div>
            <div class="card-body grid grid-cols-1 gap-5 md:grid-cols-4">
                <x-field name="patient_id_prefix" label="Prefix" required :value="$s['patient_id_prefix']" x-model="prefix" />
                <x-field class="md:col-span-2" name="patient_id_format" label="Format" required :value="$s['patient_id_format']" x-model="format" help="Tokens: {PREFIX} {YEAR} {YY} {MONTH} {SEQ}. The counter resets each year when {YEAR} is used." />
                <x-field name="patient_id_padding" label="Number digits" type="number" min="3" max="10" required :value="$s['patient_id_padding']" x-model.number="pad" />
                <p class="text-[13px] md:col-span-4">Next IDs will look like <span class="rounded bg-slate-100 px-2 py-0.5 font-mono" x-text="preview"></span>. Existing patient IDs never change.</p>
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2 class="card-title">Appointments</h2></div>
            <div class="card-body grid grid-cols-1 gap-5 md:grid-cols-3">
                <x-field name="appointment_day_start" label="Day starts" type="time" required :value="$s['appointment_day_start']" />
                <x-field name="appointment_day_end" label="Day ends" type="time" required :value="$s['appointment_day_end']" />
                <x-field name="appointment_slot_minutes" label="Slot length" type="select" required :options="collect([5, 10, 15, 20, 30, 45, 60])->mapWithKeys(fn ($m) => [$m => $m.' minutes'])" :value="$s['appointment_slot_minutes']" :empty="false" />
                <x-field class="md:col-span-3" name="appointment_types" label="Appointment types" type="textarea" rows="5" required :value="$s['appointment_types']" help="One per line." />
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2 class="card-title">Token slip</h2></div>
            <div class="card-body grid grid-cols-1 gap-5 md:grid-cols-3">
                <x-field name="token_paper_width" label="Thermal paper width" type="select" required :options="collect(config('clinic.token_papers'))->mapWithKeys(fn ($printable, $paper) => [$paper => $paper.' mm roll'])" :value="$s['token_paper_width']" :empty="false" />
                <x-field name="token_auto_print" label="After booking" type="select" required :options="['1' => 'Open the print window', '0' => 'Only show the token']" :value="$s['token_auto_print']" :empty="false" />
                <x-field name="token_footer" label="Footer line" :value="$s['token_footer']" maxlength="120" />
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2 class="card-title">Regional</h2></div>
            <div class="card-body grid grid-cols-1 gap-5 md:grid-cols-3">
                <x-field name="timezone" label="Time zone" type="select" required :options="$zones" :value="$s['timezone']" :empty="false" />
                <x-field name="date_format" label="Date format" type="select" required :options="collect(config('clinic.date_formats'))->mapWithKeys(fn ($ex, $f) => [$f => $ex])" :value="$s['date_format']" :empty="false" />
                <x-field name="time_format" label="Time format" type="select" required :options="['h:i A' => '12-hour (02:30 PM)', 'H:i' => '24-hour (14:30)']" :value="$s['time_format']" :empty="false" />
            </div>
        </section>

        <div class="flex justify-end"><button class="btn btn-primary">Save settings</button></div>
    </form>

    @if (\App\Support\Desktop\Desktop::running())
        @php($backups = app(\App\Support\Desktop\DesktopBackup::class))
        @php($last = $backups->lastBackupAt())
        <section class="card mt-6" aria-labelledby="h-backups">
            <div class="card-header"><h2 id="h-backups" class="card-title">Backups</h2></div>
            <div class="card-body space-y-4 text-[13px]">
                <dl class="grid grid-cols-1 gap-3 md:grid-cols-3">
                    <div class="md:col-span-2"><dt class="text-slate-500">Backup folder</dt><dd class="mt-0.5 break-all font-mono text-slate-900">{{ $backups->folder() }}</dd></div>
                    <div><dt class="text-slate-500">Last backup</dt><dd class="mt-0.5 {{ $backups->overdue() ? 'font-medium text-red-700' : 'text-slate-900' }}">{{ $last ? fmt_datetime($last).' ('.$last->diffForHumans().')' : 'Never' }}</dd></div>
                </dl>
                <p class="text-slate-600">The app backs up once a day (from 10:00, or as soon as it is opened after that) and keeps the newest {{ \App\Support\Desktop\DesktopBackup::KEEP }} backups. Choose a folder on a USB drive or another disk so a backup survives if this laptop fails.</p>
                @if (\App\Support\Desktop\Desktop::isLauncher())
                    {{-- Portable launcher: the browser window has no native dialogs, so type the folder and pick or upload the backup. --}}
                    @php($available = $backups->available())
                    <form method="POST" action="{{ route('desktop.backups.store') }}">@csrf<button class="btn btn-primary">Back up now</button></form>
                    <form method="POST" action="{{ route('desktop.backups.folder') }}" class="space-y-2">
                        @csrf
                        <label for="backup-folder" class="block font-medium text-slate-700">Backup folder</label>
                        <div class="flex flex-wrap gap-2">
                            <input id="backup-folder" name="folder" type="text" class="input min-w-0 flex-1 font-mono" maxlength="260" required value="{{ old('folder', $backups->folder()) }}" placeholder="E:\Clinic backups" aria-describedby="backup-folder-help">
                            <button class="btn btn-secondary">Use this folder</button>
                        </div>
                        <p id="backup-folder-help" class="text-slate-500">The full path, for example <span class="font-mono">E:\Clinic backups</span>. The folder is created if it does not exist.</p>
                        @error('folder')<p class="text-red-700" role="alert">{{ $message }}</p>@enderror
                    </form>
                    <div class="space-y-2">
                        <h3 class="font-medium text-slate-700">Restore from a backup</h3>
                        <form method="POST" action="{{ route('desktop.restore.choose') }}" class="flex flex-wrap gap-2">
                            @csrf
                            <label for="restore-backup" class="sr-only">Backup to restore</label>
                            <select id="restore-backup" name="backup" class="input min-w-0 flex-1" required @disabled($available === [])>
                                @forelse ($available as $name => $path)
                                    <option value="{{ $name }}">{{ $name }}</option>
                                @empty
                                    <option value="">No backups in the backup folder yet</option>
                                @endforelse
                            </select>
                            <button class="btn btn-secondary" @disabled($available === [])>Restore this backup…</button>
                        </form>
                        <form method="POST" action="{{ route('desktop.restore.choose') }}" enctype="multipart/form-data" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <label for="restore-upload" class="text-slate-600">Or a backup file from elsewhere:</label>
                            <input id="restore-upload" name="upload" type="file" accept=".zip" required class="min-w-0 flex-1 text-[13px]">
                            <button class="btn btn-secondary">Upload and restore…</button>
                        </form>
                        @error('backup')<p class="text-red-700" role="alert">{{ $message }}</p>@enderror
                        @error('upload')<p class="text-red-700" role="alert">{{ $message }}</p>@enderror
                    </div>
                @else
                    <div class="flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('desktop.backups.store') }}">@csrf<button class="btn btn-primary">Back up now</button></form>
                        <form method="POST" action="{{ route('desktop.backups.folder') }}">@csrf<button class="btn btn-secondary">Choose backup folder…</button></form>
                        <form method="POST" action="{{ route('desktop.restore.choose') }}">@csrf<button class="btn btn-secondary">Restore from a backup…</button></form>
                    </div>
                @endif
            </div>
        </section>
    @endif
</x-layouts.app>

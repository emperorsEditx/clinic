<x-layouts.app title="Restore a backup">
    <x-page-header title="Restore a backup" subtitle="Check that this is the backup you want before restoring it." />

    <section class="card max-w-2xl">
        <div class="card-body space-y-4 text-[13px]">
            <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div class="sm:col-span-2"><dt class="text-slate-500">File</dt><dd class="mt-0.5 break-all font-mono text-slate-900">{{ $file }}</dd></div>
                <div><dt class="text-slate-500">Made</dt><dd class="mt-0.5 text-slate-900">{{ fmt_datetime(\Illuminate\Support\Carbon::parse($manifest['created_at'])) }}</dd></div>
                <div><dt class="text-slate-500">App version</dt><dd class="mt-0.5 text-slate-900">{{ $manifest['app_version'] ?: '—' }}</dd></div>
                @foreach ($manifest['counts'] ?? [] as $table => $count)
                    <div><dt class="text-slate-500">{{ \Illuminate\Support\Str::headline($table) }}</dt><dd class="mt-0.5 tabular-nums text-slate-900">{{ number_format($count) }}</dd></div>
                @endforeach
            </dl>

            <div class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-amber-900" role="note">
                <x-icon name="warning" class="mt-0.5 size-4 shrink-0" />
                <p>Restoring replaces <strong>all</strong> current patients, visits, users and uploaded files with the contents of this backup. The current data is backed up first, so you can go back to it. Everyone is signed out afterwards; sign in with an account from the backup.</p>
            </div>

            <form method="POST" action="{{ route('desktop.restore') }}" class="space-y-4">
                @csrf
                <label class="flex items-center gap-2 text-slate-700"><input type="checkbox" name="confirm" value="1" class="rounded border-slate-300 text-brand-600 focus:ring-brand-500"> I understand that the current data will be replaced</label>
                @error('confirm')<p class="text-red-600">{{ $message }}</p>@enderror
                <div class="flex gap-2">
                    <button class="btn btn-danger">Restore this backup</button>
                    <a href="{{ route('settings.edit') }}" class="btn btn-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </section>
</x-layouts.app>

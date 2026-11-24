<x-layouts.guest title="Set up">
    <div class="w-full max-w-md">
        <div class="mb-8 text-center">
            <img src="{{ settings()->logoUrl() }}" alt="" class="mx-auto mb-4 h-12 object-contain">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">Welcome</h1>
            <p class="mt-1 text-[13px] text-slate-500">Name your clinic and create the administrator account. You can add staff and change these details later.</p>
        </div>
        <div class="card p-6">
            <form method="POST" action="{{ route('setup.store') }}" class="space-y-4">
                @csrf
                <x-field name="clinic_name" label="Clinic name" required autofocus :value="settings('clinic_name')" />
                <x-field name="timezone" label="Time zone" type="select" required :options="$zones" :value="settings('timezone')" :empty="false" />
                <hr class="border-slate-200">
                <x-field name="name" label="Your name" required autocomplete="name" />
                <x-field name="email" label="Email" type="email" required autocomplete="username" help="You will sign in with this email." />
                <x-field name="password" label="Password" type="password" required autocomplete="new-password" help="At least 8 characters with letters and numbers." />
                <x-field name="password_confirmation" label="Confirm password" type="password" required autocomplete="new-password" />
                <button class="btn btn-primary w-full py-2.5">Finish setup</button>
            </form>
        </div>
        <p class="mt-6 text-center text-xs text-slate-400">Keep this password safe. There is no password reset without an administrator.</p>
    </div>
</x-layouts.guest>

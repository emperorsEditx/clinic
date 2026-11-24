<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Desktop\DesktopBootstrap;
use App\Support\Desktop\FirstRunSetup;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

/**
 * Desktop first-run setup: names the clinic and creates the first administrator.
 * Returns 404 outside the desktop app and once any user exists.
 */
class SetupController extends Controller
{
    public function create(): View
    {
        abort_unless(FirstRunSetup::required(), 404);

        return view('auth.setup', [
            'zones' => collect(timezone_identifiers_list())->mapWithKeys(fn ($z) => [$z => $z]),
        ]);
    }

    public function store(Request $request, Settings $settings, AuditLogger $audit): RedirectResponse
    {
        abort_unless(FirstRunSetup::required(), 404);

        $data = $request->validate([
            'clinic_name' => ['required', 'string', 'max:255'],
            'timezone' => ['required', 'timezone:all'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        // Two submits at once (double click) must not create two administrators.
        $user = Cache::lock('desktop-first-run-setup', 30)->block(10, function () use ($data, $settings) {
            return DB::transaction(function () use ($data, $settings) {
                abort_unless(FirstRunSetup::required(), 404);

                if (! Role::query()->where('name', User::ROLE_ADMIN)->exists()) {
                    DesktopBootstrap::run();
                }

                $settings->set(['clinic_name' => $data['clinic_name'], 'timezone' => $data['timezone']]);

                $user = User::query()->create([
                    'name' => $data['name'],
                    'email' => strtolower($data['email']),
                    'password' => $data['password'],
                    'is_active' => true,
                ]);
                $user->syncRoles([User::ROLE_ADMIN]);

                return $user;
            });
        });

        Auth::login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();

        $audit->log('created', $user, 'Created first administrator '.$user->email.' during desktop setup', ['roles' => [User::ROLE_ADMIN]]);

        return redirect()->route('dashboard')->with('success', 'Setup complete. Welcome to '.$data['clinic_name'].'.');
    }
}

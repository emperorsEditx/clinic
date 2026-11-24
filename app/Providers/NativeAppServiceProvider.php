<?php

namespace App\Providers;

use Native\Desktop\Contracts\ProvidesPhpIni;
use Native\Desktop\Facades\Window;
use Throwable;

/**
 * Boots the desktop (NativePHP) app. Only ever loaded inside the Electron shell, never on the VPS.
 */
class NativeAppServiceProvider implements ProvidesPhpIni
{
    public function boot(): void
    {
        $devTools = (bool) config('app.debug');

        Window::open('main')
            ->title($this->title())
            ->width(1280)
            ->height(800)
            ->minWidth(1024)
            ->minHeight(680)
            ->rememberState()
            ->hideMenu()
            ->showDevTools($devTools)
            ->webPreferences(['devTools' => $devTools]);
    }

    public function phpIni(): array
    {
        return [
            'memory_limit' => '512M',
            'upload_max_filesize' => '20M',
            'post_max_size' => '25M',
        ];
    }

    /** The clinic's own name from settings; falls back if the database is not ready yet (first launch). */
    private function title(): string
    {
        try {
            $name = (string) settings('clinic_name', '');
        } catch (Throwable) {
            $name = '';
        }

        return $name !== '' ? $name : (string) config('app.name', 'Clinic');
    }
}

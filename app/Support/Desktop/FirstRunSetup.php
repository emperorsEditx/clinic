<?php

namespace App\Support\Desktop;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * The desktop app ships without any user. The first-run setup screen creates the first administrator
 * and is locked for good as soon as any user (including a soft-deleted one) exists.
 * Never required on the web/Docker deployment, whose administrator comes from DatabaseSeeder.
 */
final class FirstRunSetup
{
    public static function required(): bool
    {
        return Desktop::running()
            && Schema::hasTable('users')
            && ! User::withTrashed()->exists();
    }
}

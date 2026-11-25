<?php

namespace App\Support\Desktop;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * The launcher's APP_KEY lives in <data>\app.key. It is created once on the first launch and never
 * rotated: rotating it would make every encrypted value and session unreadable. The Go launcher reads
 * this file and passes APP_KEY to PHP; this class is the PHP-side fallback and the single definition of
 * the file format ("base64:..." on one line), so both sides agree.
 */
final class LauncherKey
{
    public const FILE = 'app.key';

    /** Return the key stored in $dataPath, creating it on first use. */
    public static function ensure(string $dataPath, string $cipher = 'AES-256-CBC'): string
    {
        $file = rtrim($dataPath, '\\/').DIRECTORY_SEPARATOR.self::FILE;

        if (is_file($file)) {
            $key = trim((string) file_get_contents($file));
            if (! str_starts_with($key, 'base64:') || base64_decode(substr($key, 7), true) === false) {
                throw new RuntimeException("The launcher key file {$file} is damaged. Restore it from a backup; do not delete it.");
            }

            return $key;
        }

        if (! is_dir($dataPath) && ! @mkdir($dataPath, 0700, true) && ! is_dir($dataPath)) {
            throw new RuntimeException("Cannot create the launcher data folder {$dataPath}.");
        }

        $key = 'base64:'.base64_encode(Encrypter::generateKey($cipher));
        // Write to a temp file and rename, so a crash never leaves a half-written key behind.
        $tmp = $file.'.tmp';
        if (file_put_contents($tmp, $key.PHP_EOL, LOCK_EX) === false || ! rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException("Cannot write the launcher key file {$file}.");
        }

        return $key;
    }
}

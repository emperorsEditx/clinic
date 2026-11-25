<?php

/*
 * Zips the staged bin and app folders into payload.zip and prints the SHA-256 of
 * the result. The build script passes that hash to the launcher.
 *
 * PHP does this because the build needs PHP anyway: a helper compiled during the
 * build is an unsigned program, and Smart App Control may refuse to run it.
 *
 *   php launcher/tools/pack-payload.php <stage folder> <zip to write>
 */

if ($argc !== 3) {
    fwrite(STDERR, "usage: pack-payload.php <stage folder> <zip to write>\n");
    exit(2);
}

try {
    echo pack_payload($argv[1], $argv[2]), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'pack-payload: '.$e->getMessage()."\n");
    exit(1);
}

function pack_fail(string $message): never
{
    throw new RuntimeException($message);
}

function pack_payload(string $stage, string $out): string
{
    $zip = new ZipArchive;
    if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        pack_fail("cannot write $out");
    }
    // Any fixed time works; zip cannot store one before 1980.
    $stamp = gmmktime(12, 0, 0, 1, 1, 2020);
    foreach (pack_entries($stage) as $name) {
        $added = str_ends_with($name, '/')
            ? $zip->addEmptyDir(rtrim($name, '/'))
            : $zip->addFile("$stage/$name", $name) && $zip->setCompressionName($name, ZipArchive::CM_DEFLATE, 9);
        if (! $added || ! $zip->setMtimeName($name, $stamp)) {
            pack_fail("cannot add $name");
        }
    }
    $zip->close() || pack_fail("cannot finish $out: ".$zip->getStatusString());

    return hash_file('sha256', $out) ?: pack_fail("cannot read $out");
}

/**
 * The entries of the stage, sorted, with forward slashes. Empty folders end in a
 * slash: the app expects its storage folders to exist.
 *
 * @return list<string>
 */
function pack_entries(string $stage): array
{
    $names = [];
    $walk = function (string $rel) use (&$walk, &$names, $stage): void {
        $children = scandir("$stage/$rel");
        if ($children === false) {
            pack_fail("cannot list $rel");
        }
        $children = array_diff($children, ['.', '..']);
        if ($children === []) {
            $names[] = "$rel/";
        }
        foreach ($children as $child) {
            $path = "$stage/$rel/$child";
            match (true) {
                is_link($path) => pack_fail("$rel/$child is a link"),
                is_dir($path) => $walk("$rel/$child"),
                is_file($path) => $names[] = "$rel/$child",
                default => pack_fail("$rel/$child is a special file"),
            };
        }
    };
    foreach (['bin', 'app'] as $top) {
        $walk($top);
    }
    sort($names, SORT_STRING);

    return $names;
}

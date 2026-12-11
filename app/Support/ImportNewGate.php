<?php

namespace App\Support;

/**
 * Replace the md5 allow-list that blocked pinnacle:import-new and astrum:import-new
 * after any edit to the importer. Both sides must agree on a version number.
 * Bump VERSION and imports.import_new_version together when import semantics change.
 */
final class ImportNewGate
{
    public const VERSION = 1;

    public static function blockReason(): ?string
    {
        if (! (bool) config('imports.import_new_enabled', true)) {
            return 'import-new is disabled (IMPORT_NEW_ENABLED=false).';
        }

        $configured = (int) config('imports.import_new_version', self::VERSION);
        if ($configured !== self::VERSION) {
            return 'import-new gate version mismatch: code expects version '.self::VERSION.', config has '.$configured.'. Refusing to run.';
        }

        return null;
    }
}

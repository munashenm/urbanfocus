<?php

return [
    /*
    | import-new commands (pinnacle:import-new, astrum:import-new, astrum:import)
    | run when this is true and the version matches App\Support\ImportNewGate::VERSION.
    | This replaces the md5 allow-list of ProductImportService / sync command files.
    */
    'import_new_enabled' => (bool) env('IMPORT_NEW_ENABLED', true),
    'import_new_version' => (int) env('IMPORT_NEW_VERSION', 1),
];

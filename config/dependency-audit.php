<?php

/**
 * docs/tasks/P-374: settings of `php artisan deps:audit`.
 *
 * A waiver is the only way to tolerate a declared hole, and it must carry an expiry date and
 * a reason. A waiver without either is ignored (and said so); when the date passes the hole
 * counts again. Example:
 *   ['advisory' => 'PKSA-xxxx-xxxx-xxxx', 'until' => '2026-11-15', 'reason' => 'fix 2.x not released yet'],
 */
return [
    'waivers' => [],
    // What the command writes and the screen reads. Scoped to the environment so that a person
    // running the command never changes what the screen's tests see.
    'result_file' => storage_path('app/dependency-audit'.(env('APP_ENV') === 'testing' ? '-testing' : '').'.json'),
    'root' => base_path(),
];

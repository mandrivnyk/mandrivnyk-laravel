<?php

namespace Tests\Feature\Deploy;

use Tests\TestCase;

/**
 * P-512: a library our own code imports must stand in OUR `require`, not arrive because some
 * other package happens to want it. `openspout` was in `composer.lock` and in `vendor/` only
 * because `filament/actions` requires it for itself; four of our files already read the owner's
 * spreadsheet with it. A minor release of Filament dropping that requirement would have broken
 * the spreadsheet for a reason that has nothing to do with spreadsheets.
 *
 * Three assertions, and the middle one is the point: the guard is worth nothing if it keeps
 * passing after we stop using the library, so it checks that the use is still there.
 */
class BorrowedLibrariesAreDeclaredTest extends TestCase
{
    public function test_openspout_is_declared_as_ours(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);

        $this->assertArrayHasKey(
            'openspout/openspout',
            $composer['require'],
            'our own code reads the fleet spreadsheet with openspout, so it belongs in our require'
        );

        $users = glob(base_path('app/Modules/Rental/Fleet/Sheet/*.php')) ?: [];
        $importing = array_filter(
            $users,
            fn (string $file) => str_contains((string) file_get_contents($file), 'use OpenSpout\\')
        );
        $this->assertNotSame([], $importing, 'if nothing imports it any more, the declaration is the thing to remove');

        $this->assertArrayNotHasKey(
            'openspout/openspout',
            $composer['require-dev'] ?? [],
            'the fleet reader is application code, not a test helper'
        );
    }
}

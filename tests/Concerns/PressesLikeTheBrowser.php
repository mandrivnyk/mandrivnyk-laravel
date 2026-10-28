<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\AssertionFailedError;

/**
 * P-238: the two helpers every "does this button really ask the policy" test needs.
 */
trait PressesLikeTheBrowser
{
    /**
     * Everything the application can write, in one hash. A control run shows it moves for each action, so
     * "it did not move" in the refusal run is a statement about the guard and not about a dead scene.
     *
     * P-316: the listing is asked for this connection's own schema. Without the argument Laravel lists every
     * user schema on the server, so the sibling test databases of other processes leaked in; a table that
     * exists only there (a migration mid-way) made `DB::table()` fail with 1146 here, and each call cost 24 times more.
     */
    protected function fingerprint(): string
    {
        $skip = ['migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];
        $parts = [];
        foreach (Schema::getTableListing(schema: DB::connection()->getDatabaseName(), schemaQualified: false) as $table) {
            if (! in_array($table, $skip, true)) {
                $parts[$table] = DB::table($table)->get()->toJson();
            }
        }
        ksort($parts);

        return md5(json_encode($parts));
    }

    /**
     * The press as the browser sends it: `mountAction`, the form's fields, `callMountedAction`, each a
     * Livewire call on the component. Not `callAction()` of Filament's test helper: that one first asserts
     * the action is visible and so would refuse on its own, whatever the server does. A modal-less action
     * runs inside `mountAction`; `$confirm = false` leaves a view-only modal (no submit) as it is.
     */
    protected function press(Testable $page, string $name, array $arguments, array $context, array $data, bool $confirm = true): void
    {
        $page->call('mountAction', $name, $arguments, $context);
        // P-251: a modal-less action runs inside `mountAction`, so a refusal (403) can come here; the page is then in a
        // failed state, there is nothing mounted to fill or confirm, and the browser would stop just the same.
        try {
            $page->assertOk();
        } catch (AssertionFailedError) {
            return;
        }
        foreach ($page->get('mountedActions') === [] ? [] : $data as $field => $value) {
            $page->set("mountedActions.0.data.{$field}", $value);
        }
        if ($confirm) {
            $page->call('callMountedAction');
        }
    }
}

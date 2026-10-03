<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * P-75: P-59 wrote the origin of a creation event into its `note`, because
 * `legacy_id` did not exist yet. P-63 added the column, so the word became a
 * second way to say the same thing, and the screen printed it to managers.
 * The origin is `legacy_id IS NOT NULL`; the word goes.
 *
 * Only the `note` of creation events that already carry a `legacy_id` is
 * touched, and only when it is exactly the marker. A creation event P-63's
 * import has not corrected yet (no `legacy_id`) keeps its marker: the import
 * rewrites that row, and the migration does not guess. Every other column,
 * `legacy_id`, `legacy_actor_id` and `type` included, stays as it is.
 *
 * down() puts the marker back on the same rows (creation events with a
 * `legacy_id` and an empty note): the pre-P-75 state.
 */
return new class extends Migration
{
    private const MARKER = 'legacy_import';

    public function up(): void
    {
        DB::table('order_events')
            ->where('type', 'create')
            ->whereNotNull('legacy_id')
            ->whereRaw('note = BINARY ?', [self::MARKER])
            ->update(['note' => null]);
    }

    public function down(): void
    {
        DB::table('order_events')
            ->where('type', 'create')
            ->whereNotNull('legacy_id')
            ->whereNull('note')
            ->update(['note' => self::MARKER]);
    }
};

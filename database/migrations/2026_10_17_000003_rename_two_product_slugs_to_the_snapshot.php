<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * P-310: production renamed two slugs on 2026-09-22 (legacy/prokat/tools/seo/kotelok-product-urls.sql);
 * our dump is older. The importer applies the same rename on every run, so this only brings the
 * rows already imported in line. The slug is matched byte for byte (BINARY): the column's
 * collation would treat spellings that differ in case or diacritics as equal. Values are written
 * in full; the Cyrillic letter is the escape U+0425.
 */
return new class extends Migration
{
    /** @return array<int, array{string, string}> legacy id => [old slug, new slug] */
    private function renames(): array
    {
        return [
            415 => ['kotelok-Fire Maple FMC-212-M-na-2-8-L', 'kotelok-fire-maple-fmc-212-m-na-2-8-l'],
            458 => ["kotelok-fire-maple--FMC-\u{0425}202-1-7L", 'kotelok-fire-maple-fmc-x202-1-7l'],
        ];
    }

    public function up(): void
    {
        foreach ($this->renames() as $legacyId => [$old, $new]) {
            DB::table('catalogue_products')->where('legacy_id', $legacyId)->whereRaw('BINARY slug = ?', [$old])->update(['slug' => $new]);
        }
    }

    public function down(): void
    {
        foreach ($this->renames() as $legacyId => [$old, $new]) {
            DB::table('catalogue_products')->where('legacy_id', $legacyId)->whereRaw('BINARY slug = ?', [$new])->update(['slug' => $old]);
        }
    }
};

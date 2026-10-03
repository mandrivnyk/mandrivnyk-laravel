<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to legacy `prokat` for P-92, over the `legacy_prokat`
 * connection (`legacy_ro`, read grants only). Every id is an `int` column and
 * is compared number-to-number; `mylang.type_id` is `varchar` and is only ever
 * cast to an integer on the PHP side after being read as text.
 */
class LegacyTagRepository implements LegacyTagSource
{
    private function connection()
    {
        return DB::connection('legacy_prokat');
    }

    private function scopedLinks()
    {
        return $this->connection()->table('shop_product_tags as pt')
            ->join('shop_product as sp', 'sp.id', '=', 'pt.product_id')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 'sp.id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q, 'sk', 'sp'));
    }

    public function tags(): Collection
    {
        $tagIds = $this->scopedLinks()->distinct()->pluck('pt.tag_id');

        return $this->connection()->table('shop_tag')
            ->whereIn('id', $tagIds)
            ->select(['id', 'name'])
            ->orderBy('id')
            ->get();
    }

    public function productTags(): Collection
    {
        return $this->scopedLinks()
            ->select(['pt.product_id as product_id', 'pt.tag_id as tag_id'])
            ->orderBy('pt.product_id')->orderBy('pt.tag_id')
            ->get();
    }

    public function totals(): array
    {
        return [
            'tags' => $this->connection()->table('shop_tag')->count(),
            'links' => $this->connection()->table('shop_product_tags')->count(),
        ];
    }

    public function tagUkNames(): array
    {
        $names = [];
        $rows = $this->connection()->table('mylang')
            ->where('type', 'tag')->where('subtype', 'value')->where('locale', 'uk_UA')
            ->whereNotNull('text')->where('text', '<>', '')
            ->select(['type_id', 'text'])->get();
        foreach ($rows as $row) {
            $names[(int) $row->type_id] = $row->text;
        }

        return $names;
    }

    public function productKeywords(): Collection
    {
        return $this->connection()->table('shop_product as sp')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 'sp.id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q, 'sk', 'sp'))
            ->whereNotNull('sp.meta_keywords')->where('sp.meta_keywords', '<>', '')
            ->whereRaw("TRIM(sp.meta_keywords) <> ''")
            ->select(['sp.id as product_id', 'sp.meta_keywords as keywords'])
            ->orderBy('sp.id')
            ->get();
    }
}

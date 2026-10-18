<?php

namespace App\Modules\Content\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to legacy `prokat.shop_page` over `legacy_prokat` (`legacy_ro`) — P-308.
 * No WHERE: hidden rows (`status = 0`) come across too.
 */
class LegacyPageRepository implements LegacyPageSource
{
    public function pages(): Collection
    {
        return DB::connection('legacy_prokat')->table('shop_page')
            ->selectRaw('id, parent_id, domain, route, name, title, url, full_url, content, create_datetime, update_datetime, sort, status, MD5(content) as content_md5, (select p.value from shop_page_params p where p.page_id = shop_page.id and p.name = \'description\') as description')
            ->orderBy('id')
            ->get();
    }
}

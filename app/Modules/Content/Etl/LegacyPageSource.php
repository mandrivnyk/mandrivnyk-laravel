<?php

namespace App\Modules\Content\Etl;

use Illuminate\Support\Collection;

/**
 * What `PageImporter` and `PageReconciler` need from legacy `prokat.shop_page` — P-308.
 * `LegacyPageRepository` is the real read-only implementation; the fixture stand-in is
 * `Tests\Support\Content\FakeLegacyPageSource`.
 */
interface LegacyPageSource
{
    /**
     * Every `shop_page` row, published or hidden, no filter. Fields: id, parent_id, domain,
     * route, name, title, url, full_url, content, create_datetime, update_datetime, sort,
     * status, description (the `description` row of `shop_page_params`; empty string when the page has none, null when the row is missing), content_md5 (md5 computed by the legacy server itself).
     *
     * @return Collection<int, object>
     */
    public function pages(): Collection;
}

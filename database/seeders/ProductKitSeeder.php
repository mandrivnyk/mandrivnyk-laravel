<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-655: the one product the owner asked to be moved into the new «Комплектація» field, so that
 * the tab can be looked at on a real page at acceptance. Everything else he curates himself in the admin.
 *
 * The move, not a copy: the words leave `description` and stand in `kit`. That is the point of the card -
 * «Комплектація більше не лежить у полі опису» - and the tab would otherwise say the same sentence twice,
 * once under «Огляд» and once under «Комплектація».
 *
 * What this costs, named here because it is real and because nothing else in the tree says it: `description`
 * of an ETL-owned product is written by `rental:catalogue:import` and compared with legacy 1:1 by
 * `rental:catalogue:verify` (`CatalogueReconciler::PRODUCT_TEXT_FIELDS`). So the next import puts the
 * sentence back into `description` and leaves `kit` filled - the text then stands twice - and a `verify`
 * run between the two reports `description, uk` and `description, ru` as a divergence for this one product.
 * That is not a property this seeder invents: ANY edit the owner makes to a description in the admin has it
 * (ADR 0029 says as much of the characteristics). The place for this seeder is therefore the dev-restore
 * recipe, AFTER the imports and after `verify-all` - which is where CLAUDE.md and docs/deployment.md put it.
 *
 * Keyed by slug, not by id (`prokat-alfa3` is product 32 on dev), and idempotent twice over: it writes `kit`
 * only where it is still empty, and it clears `description` only where the description is still EXACTLY the
 * sentence below. A word the owner has since typed over either field is his, and this seeder leaves it.
 */
class ProductKitSeeder extends Seeder
{
    public const SLUG = 'prokat-alfa3';

    /** @var array<string, string> locale => what the thing comes with, as it stood in `description` on 04.12 */
    public const KIT = [
        'uk' => '2 дуги у чохлі, 18 кілочків у чохлі, верхній тент, внутрішня кімната, відтяжки, чохол-сумка для намету',
        'ru' => '2 дуги в чехле, 18 колышков в чехле, верхний тент, внутренняя комната, оттяжки, чехол-сумка для палатки',
    ];

    public function run(): void
    {
        $productId = DB::table('catalogue_products')->where('slug', self::SLUG)->value('id');

        if ($productId === null) {
            $this->command?->warn('ProductKitSeeder: товару «'.self::SLUG.'» немає — нічого не роблю.');

            return;
        }

        foreach (self::KIT as $locale => $text) {
            $row = DB::table('catalogue_product_translations')
                ->where('catalogue_product_id', $productId)->where('locale', $locale)
                ->first(['id', 'kit', 'description']);

            if ($row === null) {
                continue;
            }

            if (trim((string) $row->kit) === '') {
                DB::table('catalogue_product_translations')->where('id', $row->id)->update(['kit' => $text]);
            }

            if (trim((string) $row->description) === $text) {
                DB::table('catalogue_product_translations')->where('id', $row->id)->update(['description' => null]);
            }
        }
    }
}

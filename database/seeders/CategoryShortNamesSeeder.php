<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-620: the short names of the sections, as the side catalogue says them. The owner wrote them
 * himself in his review of 2026-11-04, reading his mockup: «Намети / Рюкзаки / Спальники / Килимки / Меблі /
 * Альпіністське спорядження / Ремонт». They do not come from legacy, so by the rule in CLAUDE.md they live
 * in a seeder: restoring dev must bring them back. This is the ONLY place the values are written down.
 *
 * Keys are the SLUG of the category, which is what the catalogue and the storefront address it by and what
 * survives a reimport; the ids do not.
 *
 * Ukrainian only, and that is not an omission: the owner wrote seven Ukrainian words. The Russian short name
 * is his to type in the admin («Коротка назва»), and until he does the Russian catalogue shows the full name,
 * as every section without a short name does.
 *
 * The eighth line of his review, «Пальники та посуд», is NOT here: in our catalogue those are two separate
 * sections («Прокат пальників» and «Прокат котелків, посуду»), and joining them would change what the
 * catalogue holds, not how it is written. That is his decision and it is named in the card.
 *
 * Never overwrites: a short_name somebody already typed is left as it is.
 */
class CategoryShortNamesSeeder extends Seeder
{
    /** @var array<string, string> slug => the owner's short name, in Ukrainian */
    public const NAMES = [
        'prokat-arenda-palatok-kiev' => 'Намети',
        'arenda-prokat-ryukzakov-kiev' => 'Рюкзаки',
        'prokat-arenda-spalnikov-kiev' => 'Спальники',
        'arenda-prokat-kovrikov-kiev' => 'Килимки',
        'prokat-mebeli-dlya-otdykha' => 'Меблі',
        'prokat-alpinistskogo-snaryazheniya-Kiev' => 'Альпіністське спорядження',
        'remont-turisticheskogo-snaryazheniya' => 'Ремонт',
    ];

    public const LOCALE = 'uk';

    public function run(): void
    {
        self::apply();
    }

    /** @return Collection<string, ?string> the stored short name per slug, for the sections that exist */
    public static function current(): Collection
    {
        return DB::table('catalogue_category_translations as t')
            ->join('catalogue_categories as c', 'c.id', '=', 't.catalogue_category_id')
            ->where('t.locale', self::LOCALE)
            ->whereIn('c.slug', array_keys(self::NAMES))
            ->pluck('t.short_name', 'c.slug');
    }

    /** Writes each name into an EMPTY short_name of an existing section; returns how many rows changed. */
    public static function apply(): int
    {
        $ids = DB::table('catalogue_categories')->whereIn('slug', array_keys(self::NAMES))->pluck('id', 'slug');

        $changed = 0;
        foreach (self::NAMES as $slug => $name) {
            if (! isset($ids[$slug])) {
                continue;
            }

            $changed += DB::table('catalogue_category_translations')
                ->where('catalogue_category_id', $ids[$slug])
                ->where('locale', self::LOCALE)
                ->where(fn ($q) => $q->whereNull('short_name')->orWhere('short_name', ''))
                ->update(['short_name' => $name]);
        }

        return $changed;
    }
}

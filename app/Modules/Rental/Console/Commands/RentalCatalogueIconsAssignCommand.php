<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Sites\Support\CategoryIconGuess;
use App\Modules\Sites\Support\CategoryIcons;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-642 — gives every section of the catalogue a sign, so that the owner does not have to.
 *
 * The guess is {@see CategoryIconGuess} and lives there alone: words first, then the nearest ancestor whose
 * words said something. This command only decides WHAT to do with the guess and writes it.
 *
 * Idempotent, and in two senses. A second run with the same data writes nothing (the plan says «уже збігається»),
 * and a sign a PERSON chose is never touched unless `--overwrite` says so - which is the point of the card:
 * the automatic pass must not undo the manual one.
 *
 * TWO DEPARTURES FROM THE CARD, both named in it:
 *   - the name. The card suggested `catalogue:assign-icons`; every other command of this catalogue is
 *     `rental:catalogue:*`, and a lone exception is a thing to remember instead of a thing to read.
 *   - the flag. The card said `--force`; the project retired that word on 27.10 because it had come to mean
 *     two different things in two commands of one module. «Rewrite what is already there» is `--overwrite`.
 */
class RentalCatalogueIconsAssignCommand extends Command
{
    protected $signature = 'rental:catalogue:icons:assign
        {--apply : Write the icons; without it only the plan is printed}
        {--overwrite : Replace an icon that is already set, including one a person chose by hand}';

    protected $description = 'Give every catalogue section the icon its words ask for (plan only by default; never overwrites a chosen one without --overwrite)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $overwrite = (bool) $this->option('overwrite');

        $rows = DB::table('catalogue_categories as c')
            ->leftJoin('catalogue_category_translations as t', function ($join) {
                $join->on('t.catalogue_category_id', '=', 'c.id')->where('t.locale', '=', 'uk');
            })
            ->select('c.id', 'c.parent_id', 'c.icon', 'c.slug', 't.name')
            ->orderBy('c.id')
            ->get();

        $tree = $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'parent_id' => $r->parent_id === null ? null : (int) $r->parent_id,
            'name' => $r->name,
            'slug' => $r->slug,
        ])->all();

        $guessed = CategoryIconGuess::forTree($tree);

        $counts = ['write' => 0, 'same' => 0, 'kept' => 0, 'silent' => 0];
        $writes = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $has = $row->icon !== null && $row->icon !== '';
            $wants = $guessed[$id] ?? null;
            $name = trim((string) $row->name) !== '' ? (string) $row->name : '(без назви, '.$row->slug.')';

            if ($has && ! $overwrite) {
                $counts['kept']++;
                $this->line(sprintf('  %-46s уже «%s», не перезаписується', mb_substr($name, 0, 46), $row->icon));

                continue;
            }
            if ($wants === null) {
                $counts['silent']++;
                $this->line(sprintf('  %-46s слова нічого не сказали, лишається без значка', mb_substr($name, 0, 46)));

                continue;
            }
            if ($has && $row->icon === $wants) {
                $counts['same']++;

                continue;
            }

            $counts['write']++;
            $writes[$id] = $wants;
            $this->line(sprintf('  %-46s %s %s', mb_substr($name, 0, 46), $has ? $row->icon.' ->' : '->', $wants));
        }

        // A guess that names a glyph the sprite does not carry would print a broken row on the storefront,
        // and nothing else would notice: `<use>` on a missing symbol draws nothing at all.
        $unknown = array_values(array_unique(array_filter($writes, fn (string $icon) => ! CategoryIcons::has($icon))));
        if ($unknown !== []) {
            $this->components->error('Значки, яких немає в наборі: '.implode(', ', $unknown));

            return self::FAILURE;
        }

        if ($apply && $writes !== []) {
            DB::transaction(function () use ($writes) {
                foreach ($writes as $id => $icon) {
                    DB::table('catalogue_categories')->where('id', $id)->update(['icon' => $icon]);
                }
            });
        }

        $this->newLine();
        $this->components->info(sprintf(
            '%s: записати %d, уже збігається %d, збережено вибране вручну %d, без значка %d (усього %d).',
            $apply ? 'ЗАПИС' : 'ПЛАН (нічого не записано)',
            $counts['write'],
            $counts['same'],
            $counts['kept'],
            $counts['silent'],
            $rows->count(),
        ));

        if (! $apply && $counts['write'] > 0) {
            $this->line('  Щоб записати: --apply. Щоб перезаписати й вибране вручну: --apply --overwrite.');
        }

        return self::SUCCESS;
    }
}

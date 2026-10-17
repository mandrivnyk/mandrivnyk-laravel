<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueCollectionProduct;
use App\Modules\Rental\Models\CatalogueCollectionTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductRelation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `rental:catalogue:collections:import` — docs/tasks/P-309-collections-and-related-products.md.
 *
 * Collections: legacy `shop_set.id` is a string and is the slug. Names exist in Russian only
 * (no Ukrainian source: nothing is invented), so only the `ru` translation is written.
 * Entries: `shop_set_products` rows with an EMPTY set_id belong to no collection and are
 * counted, not imported; a set_id that is neither empty nor in `shop_set` stops the run.
 * Relations: kept as directed pairs, one row each, the mirror never written. Unknown
 * `type` stops the run. A source or target product that our catalogue lacks (legacy-deleted
 * or outside the import scope) is skipped and named in the summary by legacy id.
 *
 * Idempotent by the composite `legacy_id`; rows with `legacy_id IS NULL` are never touched.
 */
class CollectionImporter
{
    public function __construct(private readonly LegacyCollectionSource $legacy) {}

    public function import(): CollectionImportSummary
    {
        $s = new CollectionImportSummary;
        $sets = $this->legacy->sets()->keyBy(fn ($r) => (string) $r->id);
        $entries = $this->legacy->setProducts();
        $related = $this->legacy->related();

        $badSets = $entries->filter(fn ($r) => (string) $r->set_id !== '' && ! $sets->has((string) $r->set_id))
            ->map(fn ($r) => "{$r->set_id}:{$r->product_id}")->all();
        $badTypes = $related->filter(fn ($r) => ! isset(CatalogueProductRelation::KINDS[$r->type]))
            ->map(fn ($r) => "{$r->product_id}:{$r->type}:{$r->related_product_id}")->all();
        if ($badSets !== [] || $badTypes !== []) {
            throw new RuntimeException('legacy rows outside the known lists, nothing imported: unknown set: '.implode(', ', $badSets).'; unknown type: '.implode(', ', $badTypes));
        }

        $products = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        DB::transaction(function () use ($s, $sets, $entries, $related, $products) {
            $collectionIds = [];
            foreach ($sets as $key => $row) {
                $c = CatalogueCollection::firstOrNew(['legacy_id' => $key]);
                $c->fill([
                    'slug' => $key,
                    'sort' => (int) $row->sort,
                    'created_at' => $row->create_datetime,
                    'updated_at' => $row->edit_datetime ?? $row->create_datetime,
                ]);
                $this->save($c, $s, 'collections');
                $s->collections++;
                $collectionIds[$key] = $c->id;

                $t = CatalogueCollectionTranslation::firstOrNew(['catalogue_collection_id' => $c->id, 'locale' => 'ru']);
                $t->fill(['name' => $row->name]);
                $t->save();
                $s->translations++;
            }

            $entryKeys = [];
            foreach ($entries as $row) {
                if ((string) $row->set_id === '') {
                    $s->noSet++;

                    continue;
                }
                $key = "{$row->set_id}:{$row->product_id}";
                $pid = $products[(int) $row->product_id] ?? null;
                if ($pid === null) {
                    $s->entriesSkipped[] = $key;

                    continue;
                }
                $e = CatalogueCollectionProduct::firstOrNew(['legacy_id' => $key]);
                $e->fill(['catalogue_collection_id' => $collectionIds[(string) $row->set_id], 'catalogue_product_id' => $pid, 'sort' => (int) $row->sort]);
                $this->save($e, $s, 'entries');
                $s->entries++;
                $entryKeys[] = $key;
            }

            $relationKeys = [];
            foreach ($related as $row) {
                $key = "{$row->product_id}:{$row->type}:{$row->related_product_id}";
                $from = $products[(int) $row->product_id] ?? null;
                $to = $products[(int) $row->related_product_id] ?? null;
                if ($from === null || $to === null) {
                    $s->relationsSkipped[] = $key.' ('.($from === null ? 'source' : 'target').' not in our catalogue)';

                    continue;
                }
                $r = CatalogueProductRelation::firstOrNew(['legacy_id' => $key]);
                $r->fill(['catalogue_product_id' => $from, 'related_product_id' => $to, 'kind' => CatalogueProductRelation::KINDS[$row->type]]);
                $this->save($r, $s, 'relations');
                $s->relations++;
                $relationKeys[] = $key;
            }

            $s->pruned += CatalogueProductRelation::whereNotNull('legacy_id')->whereNotIn('legacy_id', $relationKeys)->delete();
            $s->pruned += CatalogueCollectionProduct::whereNotNull('legacy_id')->whereNotIn('legacy_id', $entryKeys)->delete();
            $s->pruned += CatalogueCollection::whereNotNull('legacy_id')->whereNotIn('legacy_id', array_keys($collectionIds))->delete();
        });

        return $s;
    }

    private function save(Model $model, CollectionImportSummary $s, string $kind): void
    {
        $created = ! $model->exists;
        $changed = $model->isDirty();
        $model->save();

        $suffix = $created ? 'Created' : ($changed ? 'Updated' : 'Unchanged');
        $s->{$kind.$suffix}++;
    }
}

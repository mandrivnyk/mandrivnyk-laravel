<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\CatalogueTagTranslation;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:tags:import` — docs/tasks/P-92-product-tags-keywords.md.
 *
 * Tags come across exactly as legacy has them. **Nothing is cleaned**: no
 * trimming, no case folding, no merging of near-duplicates, no invented tag
 * from a product name, feature or category. What the owner may want to merge
 * is counted by `TagReconciler` and decided there, not here (same class as the
 * six numeric colour names in P-89).
 *
 * Idempotent: tags are `updateOrCreate` by `legacy_id`; translations by
 * `(tag, locale)`; the product pivot is `sync()` per product. A second run
 * over the same legacy data changes nothing. `legacy_id IS NULL` rows are
 * hand-made and never touched.
 *
 * E-06 / ADR 0009: a tag with no Ukrainian name gets no `uk` row, and no row
 * is ever written with an empty name. A product without tags gets no pivot
 * rows. Keywords are not handled here at all — see `TagReconciler`.
 *
 * Writes nothing on `catalogue_products`, its translations or its variants.
 */
class TagImporter
{
    public function __construct(private readonly LegacyTagSource $legacy) {}

    public function import(): TagImportSummary
    {
        $summary = new TagImportSummary;

        DB::transaction(function () use ($summary) {
            $tags = $this->legacy->tags();
            $ukNames = $this->legacy->tagUkNames();

            $tagIds = [];
            foreach ($tags as $row) {
                $tag = CatalogueTag::updateOrCreate(['legacy_id' => (int) $row->id], []);
                $tagIds[(int) $row->id] = $tag->id;
                $summary->tags++;

                CatalogueTagTranslation::updateOrCreate(
                    ['catalogue_tag_id' => $tag->id, 'locale' => 'ru'],
                    ['name' => $row->name],
                );
                $summary->translationsRu++;

                $uk = $ukNames[(int) $row->id] ?? null;
                if ($uk !== null && trim($uk) !== '') {
                    CatalogueTagTranslation::updateOrCreate(
                        ['catalogue_tag_id' => $tag->id, 'locale' => 'uk'],
                        ['name' => $uk],
                    );
                    $summary->translationsUk++;
                } else {
                    // A uk row left by an earlier run, blanked in legacy since, goes.
                    CatalogueTagTranslation::where('catalogue_tag_id', $tag->id)->where('locale', 'uk')->delete();
                }
            }

            $productIds = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id')->all();

            $byProduct = [];
            foreach ($this->legacy->productTags() as $link) {
                $productId = $productIds[(int) $link->product_id] ?? null;
                $tagId = $tagIds[(int) $link->tag_id] ?? null;
                if ($productId === null || $tagId === null) {
                    $summary->linksSkippedNoProduct++;

                    continue;
                }
                $byProduct[$productId][$tagId] = $tagId;
            }

            foreach ($productIds as $productId) {
                $want = $byProduct[$productId] ?? [];
                // Only ETL-owned tags are reconciled: a hand-made tag
                // (legacy_id NULL) on a product stays where a person put it.
                $product = CatalogueProduct::whereKey($productId)->first();
                $have = $product->tags()->whereNotNull('catalogue_tags.legacy_id')->pluck('catalogue_tags.id')->all();
                $product->tags()->attach(array_values(array_diff($want, $have)));
                $extra = array_values(array_diff($have, $want));
                $product->tags()->detach($extra);
                $summary->productLinks += count($want);
                $summary->linksPruned += count($extra);
            }

            // Tags legacy no longer carries in scope. Their links and
            // translations go with them (ON DELETE CASCADE).
            $stale = CatalogueTag::whereNotNull('legacy_id')->whereNotIn('legacy_id', array_keys($tagIds))->get();
            foreach ($stale as $tag) {
                $tag->delete();
                $summary->tagsPruned++;
            }
        });

        return $summary;
    }
}

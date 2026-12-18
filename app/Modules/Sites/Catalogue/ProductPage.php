<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Catalogue\AttributesBlockPresenter;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Settings\ClosedDates;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-306: what the product page of the rental storefront shows, as plain arrays for the view.
 *
 * Only what the card lists: the gallery in data order, the variants with what tells them apart,
 * the type and the characteristics, the tags, the price and the tariff table. Nothing about the
 * park's stock or bookings is read here - ADR 0010; `AvailabilityStaysBehindTheBackendTest`
 * keeps it that way.
 *
 * Every variant is listed, whatever its flags: hiding some of them would itself tell a visitor
 * something about the park.
 *
 * The characteristics are not re-derived: {@see AttributesBlockPresenter} already applies the four
 * rules of P-300 (every value of a repeated characteristic, a variant's own value marked, a
 * composite dimension as one measurement, a unit only on a bare number). The storefront asks it
 * for the page's language first; the admin's order (ru, then uk) is the default it keeps.
 */
final class ProductPage
{
    public function __construct(private readonly CatalogueProduct $product, private readonly string $locale) {}

    /**
     * What the controller must eager-load on the product before building this.
     *
     * @return list<string>
     */
    public static function relations(): array
    {
        return [
            'translations', 'images', 'tags.translations', 'tariff.tiers',
            'variants.translations', 'categories.translations',
        ];
    }

    /**
     * P-322: the one place where a product's name has its whitespace collapsed - runs into one space, the ends
     * trimmed. The data may carry two spaces ("Рюкзак  на прокат ..."); the page title and description always
     * collapse them (legacy `titlemask` `set()`), so the heading, the image captions and the structured data
     * collapse them here and all say the same. The browser would have collapsed the heading on screen anyway.
     */
    /**
     * P-340: the storefront calendar's closed dates - the same list on every page (ADR 0010).
     *
     * @return list<string> `Y-m-d`
     */
    public function closedDates(): array
    {
        return ClosedDates::all();
    }

    public function name(): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->translated($this->product->translations, 'name') ?? $this->product->slug));
    }

    /**
     * P-334: the product's own short text, plain text as stored, in the page's language only. Unlike the name, no
     * fallback to another language (ADR 0009: a text in the wrong language is worse than none, as on a category);
     * `null` when the language has none or it is blank - the view then prints nothing.
     *
     * P-676: «the page's language» now means the chain of {@see ContentLocale} - which for uk and ru is the
     * language itself and nothing else, exactly as above, and for a borrowing language (de, en) is itself and
     * then Ukrainian. The exception is the owner's, 18.12, and it lives in `config('locales.borrow_default')`.
     */
    public function summary(): ?string
    {
        $text = trim((string) ContentLocale::text($this->product->translations, 'summary', $this->locale));

        return $text === '' ? null : $text;
    }

    /**
     * P-334: the product's own description, html as stored (the same as a category's), in the page's language only
     * and `null` when it has none. An inner h1 becomes an h2: the page has one h1, its name.
     */
    public function description(): ?string
    {
        $html = trim((string) ContentLocale::text($this->product->translations, 'description', $this->locale));

        return $html === '' ? null : preg_replace(['~<h1([^>]*)>~i', '~</h1>~i'], ['<h2$1>', '</h2>'], $html);
    }

    /**
     * P-655 (the owner, 04.12): what the thing comes with - «2 дуги у чохлі, 18 кілочків…» - as plain text in
     * the page's own language, `null` when this product has none.
     *
     * The same rule as {@see summary()} and {@see description()}: no fallback to the other language (ADR 0009),
     * save the borrowing languages of P-676.
     * `null` is the ordinary answer, not a gap - the page then shows no «Комплектація» tab at all, which is
     * what the owner asked for: he fills the field where there is something to say, and nothing invents it.
     */
    public function kit(): ?string
    {
        $text = trim((string) ContentLocale::text($this->product->translations, 'kit', $this->locale));

        return $text === '' ? null : $text;
    }

    /**
     * @return Collection<int, CatalogueImage> in the data's own order
     */
    public function images(): Collection
    {
        return $this->product->images;
    }

    /** ADR 0023: the product's own price, whole hryvnias; null when no variant gives one. */
    public function price(): ?int
    {
        $price = $this->product->price;

        return $price === null ? null : (int) round((float) $price);
    }

    /**
     * P-314: legacy `%prokat_price_2%`, the price of a two-day (weekend) stay, whole hryvnias.
     *
     * Legacy's `shop_prokat.price_2` is `int NOT NULL DEFAULT 0` and is exposed only for an enabled
     * tariff; ours keeps a row per *non-zero* day, and a tariff exists exactly for an enabled one
     * (`CatalogueImporter::importTariff`). So: no tariff - null (the description then has no price);
     * a tariff without a `day = 2` row - **0**, because that is what legacy holds, and its
     * description prints "за 0 грн" for it (7 of 186 enabled tariffs on 2026-10-17). The 0 is a
     * legacy quirk kept 1:1 and reported, not hidden.
     */
    public function weekendPrice(): ?int
    {
        $tariff = $this->product->tariff;
        if ($tariff === null) {
            return null;
        }

        $tier = $tariff->tiers->firstWhere('day', 2);

        return $tier === null || $tier->price === null ? 0 : (int) round((float) $tier->price);
    }

    /**
     * @return list<array{state: string, name: ?string, article: ?string, price: ?int}>
     */
    public function variants(): array
    {
        return $this->product->variants->map(fn (CatalogueProductVariant $variant) => [
            'state' => $variant->condition === VariantCondition::Used ? 'used' : 'new',
            'name' => VariantsBlockPresenter::variantColumnLabel($variant, $this->locale),
            'article' => ($variant->article ?? '') !== '' ? $variant->article : null,
            'price' => $variant->price === null ? null : (int) round((float) $variant->price),
        ])->all();
    }

    /**
     * @return array{type: ?string, rows: list<array{name: string, entries: list<array{text: string, variant: ?array{state: string, name: ?string, article: ?string}}>}>}
     */
    public function attributes(): array
    {
        $block = AttributesBlockPresenter::build($this->product, $this->locale);
        $variants = $this->product->variants->keyBy('id');

        $rows = array_map(fn (array $row) => [
            'name' => $row['name'],
            'entries' => array_map(function (array $entry) use ($variants) {
                $variant = $entry['variantId'] === null ? null : $variants->get($entry['variantId']);

                return [
                    'text' => $entry['text'],
                    'variant' => $variant === null ? null : [
                        'state' => $variant->condition === VariantCondition::Used ? 'used' : 'new',
                        'name' => VariantsBlockPresenter::variantColumnLabel($variant, $this->locale),
                        'article' => ($variant->article ?? '') !== '' ? $variant->article : null,
                    ],
                ];
            }, self::withoutVariantRepeats($row['entries'])),
        ], $block['rows']);

        return ['type' => $block['typeName'], 'rows' => array_values($rows)];
    }

    /**
     * P-646: on the storefront a variant's value is printed only where it DIFFERS from the product's
     * own value in the same row. A variant that carries exactly what the product already has there
     * adds nothing, and the mark "лише для варіанта" on such a repeat promises a difference that is
     * not there (product 32: "хакі (зелений)" and "Туристична" each printed twice).
     *
     * `AttributesBlockPresenter` is deliberately NOT touched: in the admin's read-only block the
     * variant's values stay apart from the product's own ones (ADR 0022, ADR 0029), so that screen
     * never says the product has a value only one variant has. That is data integrity for the
     * admin; for a visitor the repeat is only noise.
     *
     * Narrow on purpose - only variant against the product's OWN value. Two variants carrying the
     * same value both stay: that is a different question, and nothing here decides it.
     *
     * @param  array<int, array{text: string, variant: ?string, variantId: ?int}>  $entries
     * @return list<array{text: string, variant: ?string, variantId: ?int}>
     */
    private static function withoutVariantRepeats(array $entries): array
    {
        $own = [];
        foreach ($entries as $entry) {
            if ($entry['variantId'] === null) {
                $own[] = $entry['text'];
            }
        }

        return array_values(array_filter(
            $entries,
            fn (array $entry) => $entry['variantId'] === null || ! in_array($entry['text'], $own, true),
        ));
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return $this->product->tags
            ->map(fn ($tag) => $this->translated($tag->translations, 'name'))
            ->filter(fn (?string $name) => $name !== null && $name !== '')
            ->values()
            ->all();
    }

    /**
     * P-344: the tags with the address of their page. The address is the name printed here (P-356): a tag with no
     * Ukrainian name is printed with its Russian one, and its Ukrainian address carries that same name. `url` is
     * null only when there is no name to print at all.
     *
     * @return list<array{name: string, url: ?string}>
     */
    public function tagLinks(): array
    {
        return $this->product->tags
            ->map(function ($tag) {
                $name = $this->translated($tag->translations, 'name');

                return [
                    'name' => $name,
                    'url' => $name !== null && trim((string) $name) !== '' ? StorefrontUrl::catalogue($this->locale, 'tag', $name) : null,
                ];
            })
            ->filter(fn (array $tag) => $tag['name'] !== null && $tag['name'] !== '')
            ->values()
            ->all();
    }

    /**
     * The tariff as the data has it: a row per stored day (legacy `price_1..price_14`; an unset day is
     * no row, and no row is not printed as a price - 8 of 187 tariffs on dev have fewer than 14), then
     * the rate of every day past the last step, unless it is 0. `null` when the product has no tariff - four gas cylinders.
     *
     * @return ?array{tiers: list<array{day: int, price: int}>, next: ?int, after: int}
     */
    public function tariff(): ?array
    {
        $tariff = $this->product->tariff;
        if ($tariff === null) {
            return null;
        }

        $tiers = $tariff->tiers->sortBy('day')->values()
            ->map(fn ($tier) => ['day' => (int) $tier->day, 'price' => (int) round((float) $tier->price)])
            ->values()->all();
        $next = (float) $tariff->price_next > 0 ? (int) round((float) $tariff->price_next) : null;

        if ($tiers === [] && $next === null) {
            return null;
        }

        return ['tiers' => $tiers, 'next' => $next, 'after' => (int) $tariff->tier_count];
    }

    /**
     * P-315: the brand, for the structured data: the product's own value of the characteristic with the
     * code `brand`, first by its order, without the closing country that production's text strips
     * (`(Украина)`, `(Україна)`, `(Ukraine)`; any other country stays). `null` when it has none.
     */
    public function brand(): ?string
    {
        $value = $this->product->attributeValues()
            ->whereHas('attribute', fn ($query) => $query->where('code', 'brand'))
            ->with('option')
            ->orderBy('sort')
            ->orderBy('id')
            ->first();

        $name = trim((string) $value?->option?->value);
        $name = trim((string) preg_replace('~\s*\((?:Украина|Україна|Ukraine)\)\s*$~iu', '', $name));

        return $name === '' ? null : $name;
    }

    /**
     * P-315: the names of the categories the product lies in, in the page's language, for the structured data.
     *
     * @return list<string>
     */
    public function categoryNames(): array
    {
        return $this->product->categories
            ->map(fn ($category) => $this->translated($category->translations, 'name') ?? $category->slug)
            ->filter(fn (string $name) => $name !== '')
            ->values()
            ->all();
    }

    /** Production's `crossSelling(12)` / `upSelling(12)`: at most twelve of each. */
    public const RELATED_LIMIT = 12;

    /**
     * P-339: the related products the owner tied by hand (legacy `shop_product_related`; 95 directed links, P-309).
     * Two lists, never merged: `cross` ("with this product also rented") and `up` ("see also"). The direction is
     * the data's own - a link product -> related is read from the product, never from the related one.
     *
     * As production's `related/<kind>/<id>` collection: only PUBLISHED related products (`p.status = 1`), newest
     * first (`p.create_datetime DESC` - in the legacy data that is `id DESC` in all 484 products, 0 inversions, so
     * the legacy id stands for it; an own product, with no legacy id, is newer than any), twelve at most. The
     * cross list drops the product itself (production does; the up list does not). Nothing about the park's
     * stock is read - ADR 0010.
     *
     * @return array{cross: list<array<string, mixed>>, up: list<array<string, mixed>>}
     */
    public function related(): array
    {
        $lists = [];
        foreach (['cross', 'up'] as $kind) {
            $query = DB::table('catalogue_product_relations as r')
                ->join('catalogue_products as t', 't.id', '=', 'r.related_product_id')
                ->where('r.catalogue_product_id', $this->product->id)
                ->where('r.kind', $kind)
                ->where('t.is_published', true);
            if ($kind === 'cross') {
                $query->where('t.id', '!=', $this->product->id);
            }
            $ids = $query->orderByRaw('t.legacy_id IS NULL DESC')->orderByDesc('t.legacy_id')->orderByDesc('t.id')
                ->limit(self::RELATED_LIMIT)->pluck('t.id')->map(static fn ($id) => (int) $id);

            $loaded = CatalogueProduct::query()->with(['translations', 'variants', 'images', 'tariff.tiers'])->whereIn('id', $ids)->get()->keyBy('id');
            $lists[$kind] = $ids->map(fn (int $id) => [
                'name' => $this->translated($loaded[$id]->translations, 'name') ?? $loaded[$id]->slug,
                // P-590/591: a card is named by its id on the guest lists, so every builder of one gives it.
                'id' => $id,
                'url' => StorefrontUrl::catalogue($this->locale, 'product', $loaded[$id]->slug),
                'image' => $loaded[$id]->images->first(),
                'prices' => ProductCards::pricesOf($loaded[$id]),
            ])->all();
        }

        return $lists;
    }

    /**
     * @param  Collection<int, object>  $translations
     */
    private function translated(Collection $translations, string $field): ?string
    {
        $row = ContentLocale::row($translations, $this->locale);

        return $row?->{$field};
    }
}

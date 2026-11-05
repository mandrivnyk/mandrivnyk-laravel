<?php

namespace App\Modules\Sites\Support;

use App\Modules\Content\Models\StaticPage;

/**
 * P-619: the addresses the owner's SOLAR theme names, resolved to OUR routes and nothing else.
 *
 * The kit arrived with `/catalog`, `/shop`, `/kits` and the like - its README says plainly that they are
 * examples and that the real ones come from the project. This class is that one place. Nothing here invents
 * a page: every address is a route we serve, and where we have no page the key is simply absent, so the
 * template leaves the link out rather than printing one into nowhere.
 *
 * Where each one comes from, and why by `legacy_id` and not by slug: a slug belongs to a LANGUAGE (P-312,
 * `kontakti/` and `contact/` are one page), so naming the Ukrainian one here would quietly serve the wrong
 * address under `/ru/`. The id does not move.
 *
 *   home, catalog, search, cart, login, account   our own routes
 *   rules          the slug the landings already name (`sites.landings.links`), not a row - it is printed
 *   delivery       whether or not the page exists, exactly as this page printed it before the redesign
 *   contacts  1    «Контакти»
 *   privacy  22    «Політика конфіденційності» - absent in Russian, and so is the link
 *   sale      7    «Спорядження для туризму б/в» - the kit calls it «Купити спорядження»
 *   repair         the repair ROOT of the catalogue (`sites.prokat.menu.apart`, P-451/P-558)
 *   kits, prices   anchors on the home page itself: the sets (P-309) and the price table (P-456) are
 *                  sections of this very page, so the design's links reach them without a page of their own
 */
final class SolarLinks
{
    /** The information pages of the theme, by the id that outlives a rename. */
    private const PAGES = ['contacts' => 1, 'privacy' => 22, 'sale' => 7];

    /** @return array<string, string> the keys the theme asks for, minus any page this language has not got */
    public static function of(string $locale): array
    {
        $links = [
            'home' => StorefrontUrl::path($locale),
            'catalog' => StorefrontUrl::catalogue($locale, 'category', (string) config('sites.landings.categories.catalogue')),
            'search' => StorefrontUrl::path($locale, 'search'),
            'cart' => StorefrontUrl::path($locale, 'cart'),
            'login' => StorefrontUrl::path($locale, 'account/login'),
            'account' => StorefrontUrl::path($locale, 'account'),
            // The sets and the price table are sections of the home page, so the design reaches them by anchor.
            'kits' => '#sn-kits',
            'prices' => '#sn-prices',
            // The two the landings already name in the config, by the same keys: the home page printed them
            // that way before the redesign, and a link that depends on a row being there would come and go.
            'rules' => StorefrontUrl::path($locale, (string) config("sites.landings.links.{$locale}.rules")),
            'delivery' => StorefrontUrl::path($locale, (string) config("sites.landings.links.{$locale}.delivery")),
        ];

        // P-629: v3 names two more of our own pages - the blog in the navigation and the footer, and the
        // page of questions. Both are addresses we serve; a language whose blog does not exist simply has
        // no key, and the template leaves the link out.
        if (config("sites.blogs.{$locale}.path") !== null) {
            $links['blog'] = StorefrontUrl::blog($locale);
        }
        $faq = (string) config("sites.landings.links.{$locale}.faq");
        if ($faq !== '') {
            $links['faq'] = StorefrontUrl::path($locale, $faq);
        }

        $repair = (array) config('sites.prokat.menu.apart');
        if ($repair !== []) {
            $links['repair'] = StorefrontUrl::catalogue($locale, 'category', (string) $repair[0]);
        }

        foreach (self::slugs($locale) as $key => $slug) {
            $links[$key] = StorefrontUrl::path($locale, $slug);
        }

        return $links;
    }

    /**
     * The slug each named page has IN THIS LANGUAGE, asked of the data every time.
     *
     * A page the owner hides or renames must change the link on the NEXT view, not after a restart - the
     * same reason {@see InfoPages} memoises nothing. One query serves the whole header and footer.
     *
     * @return array<string, string>
     */
    private static function slugs(string $locale): array
    {
        $rows = StaticPage::query()
            ->whereIn('legacy_id', array_values(self::PAGES))
            ->where('is_published', true)
            ->with(['translations' => fn ($q) => $q->where('locale', $locale)])
            ->get(['id', 'legacy_id']);

        $byId = [];
        foreach ($rows as $page) {
            $slug = trim((string) $page->translations->first()?->slug);
            if ($slug !== '') {
                $byId[(int) $page->legacy_id] = $slug;
            }
        }

        $found = [];
        foreach (self::PAGES as $key => $legacyId) {
            if (isset($byId[$legacyId])) {
                $found[$key] = $byId[$legacyId];
            }
        }

        return $found;
    }
}

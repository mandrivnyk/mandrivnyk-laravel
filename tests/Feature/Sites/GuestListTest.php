<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\GuestLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-590: «Переглянуті» - the page of a list the visitor keeps in his own browser.
 *
 * The cookie is written by a script and read by the server, and the two halves are a silent pair: nothing in PHP
 * can see a browser change its mind about the format. So the cookie here is written exactly as
 * `public/js/guest-lists.js` writes it - a comma-separated list of ids, newest first - and the page is asked what
 * it made of it.
 *
 * What the page must never do is as important as what it shows: it does not write (E-06 stands, the list is in the
 * browser and nowhere else), and it does not quietly mend the visitor's cookie when an id has gone off the site.
 */
class GuestListTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function rentable(string $slug, ?string $uk = null, bool $published = true): int
    {
        $product = $this->product($slug, published: $published, uk: $uk);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        for ($day = 1; $day <= 3; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }

        return (int) $product->id;
    }

    /** @return list<string> the names on the page, in the order it prints them */
    private function namesOn(string $html): array
    {
        preg_match_all('~<li[^>]*data-list-item[^>]*>.*?<span>([^<]+)</span>~s', $html, $m);

        return $m[1];
    }

    public function test_the_page_shows_the_cookies_products_in_the_cookies_order(): void
    {
        $first = $this->rentable('p590-tent', 'Намет P-590');
        $second = $this->rentable('p590-bag', 'Рюкзак P-590');

        // Newest first, as the script writes it: the bag was looked at after the tent.
        $html = $this->withUnencryptedCookie(GuestLists::VIEWED, $second.','.$first)
            ->get($this->at('/viewed/'))->assertOk()->getContent();

        $this->assertSame(['Рюкзак P-590', 'Намет P-590'], $this->namesOn($html));
        $this->assertStringContainsString('<h1>Переглянуті</h1>', $html);
        // A list of a visitor's own cookie has nothing to offer a crawler.
        $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html);
        // And the bar's own counter says the same two.
        $this->assertSame(1, preg_match('~<li data-bar-node="viewed">.*?data-bar-count[^>]*>2<~s', $html));
    }

    public function test_an_id_that_is_not_a_published_product_is_simply_not_there(): void
    {
        $shown = $this->rentable('p590-shown', 'Видимий');
        $hidden = $this->rentable('p590-hidden', 'Прихований', published: false);

        $html = $this->withUnencryptedCookie(GuestLists::VIEWED, $hidden.','.$shown.',999999')
            ->get($this->at('/viewed/'))->assertOk()->getContent();

        $this->assertSame(['Видимий'], $this->namesOn($html), 'an unpublished one and one that is not there at all');
        // The visitor's cookie is HIS: the page does not send back a tidied one behind his back.
        $this->assertEmpty(array_filter(
            $this->withUnencryptedCookie(GuestLists::VIEWED, $hidden.','.$shown)->get($this->at('/viewed/'))->headers->getCookies(),
            fn ($cookie) => $cookie->getName() === GuestLists::VIEWED,
        ));
    }

    public function test_an_empty_list_says_so_and_offers_the_way_on(): void
    {
        $html = $this->get($this->at('/viewed/'))->assertOk()->getContent();

        $this->assertStringContainsString('Ви ще нічого не дивилися.', $html);
        $this->assertSame([], $this->namesOn($html));
        $this->assertStringContainsString('Продовжити вибір', $html);
    }

    public function test_the_russian_page_is_the_same_list_in_its_own_words(): void
    {
        $id = $this->rentable('p590-ru', 'Намет');

        $html = $this->withUnencryptedCookie(GuestLists::VIEWED, (string) $id)
            ->get($this->at('/ru/viewed/'))->assertOk()->getContent();

        $this->assertStringContainsString('<h1>Просмотренные</h1>', $html);
        $this->assertStringContainsString('href="/ru/product/p590-ru/"', $html);
    }

    /** The button belongs to the list page; a category, a tag and the search print the card they always did. */
    public function test_the_remove_button_is_only_on_a_list_page(): void
    {
        $id = $this->rentable('p590-only', 'Намет');
        $category = $this->category('p590-cat');
        $category->products()->attach($id, ['sort' => 0]);
        // Both halves, or the listing is empty and the assertion below passes by saying nothing - a card has to be
        // on that page for «the remove button is not on it» to mean anything.
        CatalogueProduct::whereKey($id)->update(['catalogue_category_id' => $category->id]);

        $list = $this->withUnencryptedCookie(GuestLists::VIEWED, (string) $id)->get($this->at('/viewed/'))->assertOk()->getContent();
        $this->assertStringContainsString('data-list-remove="viewed" data-product="'.$id.'"', $list);
        // Printed hidden: without the script there is nothing that could write the cookie, so there is nothing to press.
        $this->assertSame(1, preg_match('~<button type="button" class="list-remove"[^>]*hidden>~', $list));

        $listing = $this->get($this->at('/category/p590-cat/'))->assertOk()->getContent();
        $this->assertStringContainsString('Намет', $listing, 'the card really is on the listing');
        $this->assertStringNotContainsString('data-list-remove', $listing);
    }

    /** E-06: a list is the browser's. Opening the page writes nothing - asked of the database itself, not of the code. */
    public function test_opening_the_page_writes_nothing(): void
    {
        $id = $this->rentable('p590-quiet', 'Намет');

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower(trim($query->sql));
        });

        $this->withUnencryptedCookie(GuestLists::VIEWED, (string) $id)->get($this->at('/viewed/'))->assertOk();

        $this->assertNotEmpty($statements, 'the page did ask the database something');
        foreach ($statements as $sql) {
            $this->assertStringStartsWith('select', $sql, 'the page wrote: '.$sql);
        }
    }

    /** The product page names the product the script records, and names it the way legacy does. */
    public function test_the_product_page_names_its_own_id_for_the_script(): void
    {
        $id = $this->rentable('p590-page', 'Намет');

        $html = $this->get($this->at('/product/p590-page/'))->assertOk()->getContent();

        $this->assertStringContainsString('<h1 data-product="'.$id.'">Намет</h1>', $html);
    }
}

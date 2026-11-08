<?php

namespace Tests\Browser;

use App\Modules\Content\Models\Blog;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-629: the home page in SOLAR v3, in a real Chrome.
 *
 * The card asks for a page that matches `docs/design/solar-v3-kit/preview.html` on a wide screen and on a
 * phone, and three of its lines can only be said by a browser: that the face really is Manrope and not the
 * fallback, that the photograph is PAINTED and not merely written in the markup, and that the page does not
 * slide sideways at any of the widths the card names.
 *
 * It replaces the measurement P-619 made of the first solar home - the same three questions, asked of the
 * page that now stands there. What was proved then and still matters is kept: the content lines up with the
 * header and the footer (his review of 04.11), and the page carries no storefront texture behind it.
 */
class SolarHomeTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /** The widths of the card, and the two wide ones the owner reads the page on. */
    private const WIDTHS = [2000, 1680, 1440, 1024, 768, 390, 375, 320];

    public function test_the_home_is_v3_at_every_width_the_card_names(): void
    {
        $this->category('v3-cat', uk: 'Намети');

        $this->browse(function (Browser $browser) {
            foreach (self::WIDTHS as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('main#main.container');

                [$seen] = $browser->script(<<<'JS'
                    const box = document.querySelector('main#main.container').getBoundingClientRect();
                    const head = document.querySelector('header.site-header .header-main').getBoundingClientRect();
                    const foot = document.querySelector('footer.footer .footer-main').getBoundingClientRect();
                    const hero = document.querySelector('.hero-photo');
                    const over = [];
                    for (const el of document.querySelectorAll('body *')) {
                        const s = getComputedStyle(el);
                        if (s.display === 'none' || s.visibility === 'hidden' || s.position === 'fixed') continue;
                        const r = el.getBoundingClientRect();
                        if (r.width === 0) continue;
                        if (r.right > window.innerWidth + 1 || r.left < -1) {
                            over.push(el.tagName.toLowerCase() + (typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).join('.') : ''));
                        }
                    }
                    return [{
                        viewport: window.innerWidth,
                        page: document.documentElement.scrollWidth,
                        over: over.slice(0, 6),
                        containerWidth: Math.round(box.width),
                        containerLeft: Math.round(box.left),
                        containerRight: Math.round(document.documentElement.clientWidth - box.right),
                        headLeft: Math.round(head.left),
                        headRight: Math.round(head.right),
                        footLeft: Math.round(foot.left),
                        footRight: Math.round(foot.right),
                        mainLeft: Math.round(box.left),
                        mainRight: Math.round(box.right),
                        // The face of the page, as the browser resolved it - not as the stylesheet asked.
                        font: getComputedStyle(document.body).fontFamily.split(',')[0].replace(/"/g, ''),
                        manrope: document.fonts.check('800 32px Manrope'),
                        heroSrc: hero ? hero.getAttribute('src') : null,
                        heroPainted: hero ? (hero.complete && hero.naturalWidth > 0) : false,
                        heroNatural: hero ? [hero.naturalWidth, hero.naturalHeight] : null,
                        // P-620/P-629: a field under 16 px makes iOS zoom the whole page when it takes focus.
                        fields: [].map.call(document.querySelectorAll('.finder input[type=date], .search input'), e => Math.round(parseFloat(getComputedStyle(e).fontSize))),
                        htmlPaint: getComputedStyle(document.documentElement).backgroundImage,
                        bodyPaint: getComputedStyle(document.body).backgroundImage,
                        // The landscape of v3 is drawn by the theme's own pseudo-elements - in the margins
                        // of the page and before the footer - and not as a ground under the content.
                        marginPaint: getComputedStyle(document.body, '::before').backgroundImage,
                        footerPaint: getComputedStyle(document.querySelector('.footer'), '::before').backgroundImage,
                    }];
                JS)[0];

                fwrite(STDERR, "\nP-629 home at {$width} px: ".json_encode($seen, JSON_UNESCAPED_SLASHES)."\n");
                $browser->screenshot("p629-home-{$width}");

                $this->assertSame($width, $seen['viewport'], "the window really is {$width} px wide");
                $this->assertLessThanOrEqual($seen['viewport'], $seen['page'], "the page slides sideways at {$width} px: ".json_encode($seen['over'], JSON_UNESCAPED_UNICODE));

                // The container of v3 is 1280 at most, centred, and the content lines up with the chrome.
                $this->assertLessThanOrEqual(1280, $seen['containerWidth'], 'the container keeps the width of the kit');
                $this->assertEqualsWithDelta($seen['containerLeft'], $seen['containerRight'], 2, "the container is centred at {$width} px");
                $this->assertSame($seen['headLeft'], $seen['mainLeft'], "the content starts where the header does at {$width} px");
                $this->assertSame($seen['footRight'], $seen['mainRight'], "the content ends where the footer does at {$width} px");

                // Manrope, locally, and really used.
                $this->assertSame('Manrope', $seen['font'], 'the page is set in the face the kit ships');
                $this->assertTrue($seen['manrope'], 'Manrope is loaded, not merely named');

                // The photograph, painted.
                $this->assertSame('/images/solar/v3/hero.webp', $seen['heroSrc']);
                $this->assertTrue($seen['heroPainted'], 'the hero photograph did not load');
                $this->assertSame([1536, 1024], $seen['heroNatural']);

                $this->assertCount(3, $seen['fields'], 'the search and the two dates');
                if ($width <= 600) {
                    foreach ($seen['fields'] as $i => $size) {
                        $this->assertGreaterThanOrEqual(16, $size, "field {$i} zooms an iPhone at {$width} px");
                    }
                }

                // The texture of the storefront's own frame is not behind this page.
                $this->assertStringNotContainsString('skulls', $seen['htmlPaint']);
                $this->assertStringNotContainsString('skulls', $seen['bodyPaint']);
                // And the landscape of the kit IS - in the margins of the page, which is where it draws it.
                // The margins are where the landscape stands, so it stands where there ARE margins: the kit
                // turns it off below 900 px, measured here - 1024 draws it, 768 does not.
                if ($width >= 900) {
                    $this->assertStringContainsString('landscape.svg', $seen['marginPaint'], "the landscape of v3 stands in the margins at {$width} px");
                }
                $this->assertStringContainsString('landscape.svg', $seen['footerPaint'], 'and before the footer');
                $this->assertSame('none', $seen['bodyPaint'], 'and it is not a ground under the content');
            }
        });
    }

    /**
     * P-629, the owner's review of 06.11, finding 3: the forest of the kit was drawn in FRONT of the cards
     * of «Корисне перед походом».
     *
     * Two layers draw it, and the claim is about both. The one in the margins (`.solar::before`) had no
     * `z-index` at all, so, being positioned, it painted ABOVE every in-flow block of the page - the mask
     * that keeps it in the margins is the only reason it was not over the content everywhere. The one
     * before the footer (`.footer::before`) is raised by its own `top`, and raised far enough it reaches up
     * into the section of articles.
     *
     * What is asked here is the result, not the rules: the band of the lower layer, computed from the
     * footer's own rect and the pseudo-element's `top`, must begin BELOW the last card; and both layers
     * must be strictly behind (`z-index: -1`), which is the only state in which nothing of theirs can land
     * on a card whatever a later rule does to their geometry.
     */
    public function test_the_landscape_is_strictly_behind_the_content_and_clear_of_the_articles(): void
    {
        $this->category('v3-layer', uk: 'Намети');
        // The section this is about exists only where there are posts to fill it.
        $blog = Blog::create(['locale' => 'uk', 'slug' => (string) config('sites.blogs.uk.blog'), 'name' => 'Журнал', 'status' => 'public', 'sort' => 0]);
        foreach (['shcho-vzyaty-v-pohid' => 'Що взяти в похід', 'yak-obraty-namet' => 'Як обрати намет'] as $slug => $title) {
            $blog->posts()->create(['slug' => $slug, 'title' => $title, 'status' => 'published', 'published_at' => '2026-10-01 10:00:00', 'body' => '<p>текст</p>']);
        }

        $this->browse(function (Browser $browser) {
            $all = [];
            foreach ([1920, 1600, 1024, 768, 390] as $width) {
                $this->viewport($browser, $width, 950);
                $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('main#main.container');

                [$seen] = $browser->script(<<<'JS'
                    const px = v => Math.round(parseFloat(v) || 0);
                    const foot = document.querySelector('.footer');
                    const footBox = foot.getBoundingClientRect();
                    const before = getComputedStyle(foot, '::before');
                    const cards = [...document.querySelectorAll('.journal .article')];
                    const last = cards.length ? cards[cards.length - 1].getBoundingClientRect() : null;
                    return [{
                        cards: cards.length,
                        marginZ: getComputedStyle(document.body, '::before').zIndex,
                        // Below 900 px the kit draws no landscape in the margins - there are none - so the
                        // layer is asked about only where it exists.
                        marginDrawn: getComputedStyle(document.body, '::before').backgroundImage.includes('landscape'),
                        footerZ: before.zIndex,
                        // P-637: what makes that -1 MEAN «behind the page». While the footer carried
                        // `isolation: isolate` it was its own stacking context, so the layer was negative
                        // only inside it - and that context paints after the whole flow, which is why the
                        // ridge lay OVER the cards and P-629 had to hold it down by geometry instead.
                        footerIsolation: getComputedStyle(foot).isolation,
                        footerOwnZ: getComputedStyle(foot).zIndex,
                        // The band the lower layer paints, in the page's own coordinates.
                        bandTop: Math.round(footBox.top + window.scrollY + px(before.top)),
                        bandBottom: Math.round(footBox.top + window.scrollY + px(before.top) + px(before.height)),
                        articlesBottom: last ? Math.round(last.bottom + window.scrollY) : null,
                        footerTop: Math.round(footBox.top + window.scrollY),
                    }];
                JS)[0];

                fwrite(STDERR, "\nP-629 landscape at {$width}: ".json_encode($seen)."\n");
                $all[$width] = $seen;
            }

            $this->viewport($browser, 1600, 950);
            $browser->visit('http://'.config('sites.prokat.host').':8000/');
            $browser->script("document.querySelector('.journal').scrollIntoView({block: 'center'});");
            $browser->screenshot('p629-journal-1600');
            $browser->script("document.querySelector('.kits').scrollIntoView({block: 'center'});");
            $browser->screenshot('p629-kits-1600');

            foreach ($all as $width => $seen) {
                $this->assertSame(2, $seen['cards'], 'the page really has the two cards this is about');
                if ($seen['marginDrawn']) {
                    $this->assertSame('-1', $seen['marginZ'], "{$width}: the landscape in the margins is behind the page, not over it");
                }
                $this->assertSame('-1', $seen['footerZ'], "{$width}: and so is the one before the footer");
                $this->assertSame('auto', $seen['footerIsolation'], "{$width}: the footer makes no stacking context, so that -1 reaches the page's own and means BEHIND");
                $this->assertSame('auto', $seen['footerOwnZ'], "{$width}: and neither does a z-index of its own");

                // P-637 replaced what stood here. P-629 asked that the band BEGIN below the last card, and
                // had to: the layer was painted over the page, so the only way to keep it off the cards was
                // to keep it away from them. It is behind the page now - the two assertions above are what
                // says so - and may rise as far as the picture is tall. What must still hold is the other
                // end: the band stops where the footer starts, because the footer's own background is
                // opaque and would swallow whatever reached past it.
                $this->assertSame($seen['footerTop'], $seen['bandBottom'], "{$width}: the band ends exactly where the footer begins");
            }

        });
    }

    /**
     * P-629, the owner's review of 06.11, finding 3 - and the RULE he wrote beside it: text over an image is
     * checked for readability before it is called done.
     *
     * The tiles of «Готові комплекти» carried a DARK heading: `h1,h2,h3{color:#222}` of the storefront is a
     * declaration on the element, and a declaration beats the white the tile hands down by inheritance -
     * `!important` on the parent does not reach it. So the heading was dark over a photograph, and under
     * the kit's own gradient it was dark on dark.
     *
     * What a browser can say here is the pair the defect was made of: the colour the cascade COMPUTES for
     * the text, and whether there is a scrim under it at all. It cannot read the pixel behind the letter -
     * nothing in this suite can - so the screenshot `p629-kits-1600.png` stays the eye's part of the check.
     */
    public function test_the_headings_over_the_photographs_are_light_and_stand_on_a_scrim(): void
    {
        $this->category('v3-kit', uk: 'Намети');

        $this->browse(function (Browser $browser) {
            foreach ([1600, 390] as $width) {
                $this->viewport($browser, $width, 950);
                $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('.kit h3');

                [$seen] = $browser->script(<<<'JS'
                    // The relative luminance of a computed colour, as WCAG defines it.
                    const lum = css => { const n = css.match(/[0-9.]+/g).slice(0, 3).map(Number).map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * n[0] + 0.7152 * n[1] + 0.0722 * n[2]; };
                    const tiles = [...document.querySelectorAll('.kit')];
                    return [{
                        tiles: tiles.length,
                        headings: tiles.map(t => Math.round(lum(getComputedStyle(t.querySelector('h3')).color) * 100)),
                        captions: tiles.map(t => { const p = t.querySelector('p'); return p ? Math.round(lum(getComputedStyle(p).color) * 100) : null; }),
                        scrim: getComputedStyle(tiles[0], '::after').backgroundImage,
                    }];
                JS)[0];

                fwrite(STDERR, "\nP-629 tiles at {$width}: ".json_encode($seen)."\n");

                $this->assertGreaterThanOrEqual(3, $seen['tiles'], 'the three tiles of the design are on the page');
                foreach ($seen['headings'] as $i => $luminance) {
                    $this->assertGreaterThanOrEqual(85, $luminance, "{$width}: the heading of tile {$i} is light over its photograph");
                }
                foreach ($seen['captions'] as $i => $luminance) {
                    if ($luminance !== null) {
                        $this->assertGreaterThanOrEqual(85, $luminance, "{$width}: the caption of tile {$i} is light too");
                    }
                }
                $this->assertStringContainsString('linear-gradient', $seen['scrim'], 'and there is a scrim between the words and the picture');
                $browser->script("document.querySelector('.kits').scrollIntoView({block: 'center'});");
                $browser->screenshot("p629-kits-{$width}");
            }
        });
    }

    /**
     * P-629, the owner's review of 06.11 (his eighth note, which refines the fourth): an empty date field
     * drew «дд.мм.рррр» - the browser's format mask - where the shop's own words belong, and the ring the
     * kit puts round a focused field was 3 px with 5 px of air, which on a small box reads as an error.
     *
     * A native `<input type="date">` has no placeholder, so the name is a span over the field and the
     * field's own text is transparent while it is empty; `date-input.js` marks the state because only the
     * browser knows whether a value is there. That is three moving parts, and only a browser can say they
     * meet: the attribute, the computed colour of the field, and what is actually drawn over it.
     */
    public function test_an_empty_date_field_says_its_name_and_a_focused_one_is_barely_ringed(): void
    {
        $this->category('v3-dates', uk: 'Намети');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 950);
            $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('.finder .date-field');

            [$empty] = $browser->script(<<<'JS'
                const box = document.querySelector('.finder .date-field');
                const input = box.querySelector('input[type=date]');
                const label = box.querySelector('.date-field__label');
                return [{
                    marked: box.hasAttribute('data-empty'),
                    value: input.value,
                    // P-636 (the owner, 07.11): the browser draws «дд.мм.рррр» in a shadow part of its
                    // own, which the field's `color` does not reach - so the mask lay under the overlay
                    // and both were read at once. This is the part itself.
                    maskColour: getComputedStyle(input, '::-webkit-datetime-edit').color,
                    // Transparent means the mask is not drawn: the colour is the only thing that paints it.
                    fieldColour: getComputedStyle(input).color,
                    labelShown: getComputedStyle(label).display !== 'none',
                    labelText: label.textContent.trim(),
                }];
            JS)[0];
            fwrite(STDERR, "\nP-629 date field, empty: ".json_encode($empty, JSON_UNESCAPED_UNICODE)."\n");

            $this->assertTrue($empty['marked'], 'the empty field is marked as empty');
            $this->assertSame('', $empty['value']);
            $this->assertSame('rgba(0, 0, 0, 0)', $empty['fieldColour'], 'the browser\'s format mask is not painted');
            $this->assertSame('rgba(0, 0, 0, 0)', $empty['maskColour'], 'and the shadow part that really draws it is not painted either (P-636)');
            $this->assertTrue($empty['labelShown'], 'the name of the field is drawn in its place');
            $this->assertSame('Дата отримання', $empty['labelText']);

            // A value, and the field goes back to being a field.
            [$filled] = $browser->script(<<<'JS'
                const box = document.querySelector('.finder .date-field');
                const input = box.querySelector('input[type=date]');
                input.value = '2031-03-04';
                input.dispatchEvent(new Event('input', {bubbles: true}));
                const label = box.querySelector('.date-field__label');
                return [{marked: box.hasAttribute('data-empty'), fieldColour: getComputedStyle(input).color, labelShown: getComputedStyle(label).display !== 'none'}];
            JS)[0];
            fwrite(STDERR, 'P-629 date field, filled: '.json_encode($filled).PHP_EOL);

            $this->assertFalse($filled['marked'], 'a field with a date in it is not empty');
            $this->assertNotSame('rgba(0, 0, 0, 0)', $filled['fieldColour'], 'the date is painted');
            $this->assertFalse($filled['labelShown'], 'and the name steps aside');

            // The ring: the owner asked for it to be all but gone, and never for nothing at all.
            [$ring] = $browser->script(<<<'JS'
                const input = document.querySelectorAll('.finder .date-field input')[1];
                input.focus();
                const s = getComputedStyle(input);
                return [{width: s.outlineWidth, style: s.outlineStyle, colour: s.outlineColor, offset: s.outlineOffset, border: s.borderColor}];
            JS)[0];
            fwrite(STDERR, 'P-629 date field, focused: '.json_encode($ring).PHP_EOL);
            $browser->screenshot('p629-dates-1600');

            $this->assertLessThanOrEqual(1, (int) $ring['width'], 'the ring round a focused date field is a line, not a band');
            // P-636: and it is DRAWN. `outline: none` leaves the width at `medium` - 3 px - with the style
            // off, so a width alone cannot tell a thin mark from no mark.
            $this->assertNotSame('none', $ring['style'], 'the keyboard still has something to see');
            $this->assertSame('0px', $ring['offset'], 'and it sits on the field, not around it');
        });
    }

    /**
     * P-629, the owner's fifteenth note of 06.11: the coral button of this theme turned GREEN the moment it
     * was pressed. The green came from P-618's interim theme - `main button[type="submit"]:focus` - which
     * outweighs the theme's own base (0,2,2 against 0,2,0), and a click is what gives a button focus. The
     * theme had a `:hover` and no `:focus` at all, so nothing of its own stood in the way.
     *
     * The claim is the colour in every state a visitor can put the button in, read from the browser: at
     * rest, focused, and focused from the keyboard. `:active` is held by the same declaration as `:focus`,
     * which is why it is written there and not asserted separately - a browser cannot be asked to hold a
     * mouse button down and report a colour at the same time.
     */
    public function test_a_button_of_the_theme_is_coral_in_every_state_and_never_green(): void
    {
        $this->category('v3-button', uk: 'Намети');

        $this->browse(function (Browser $browser) {
            foreach ([1600, 390] as $width) {
                $this->viewport($browser, $width, 950);
                $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('.finder button[type=submit]');

                [$seen] = $browser->script(<<<'JS'
                    const paint = el => { const s = getComputedStyle(el); return (s.backgroundColor + ' ' + s.backgroundImage); };
                    const button = document.querySelector('.finder button[type=submit]');
                    const rest = paint(button);
                    button.focus();
                    const focused = paint(button);
                    const ring = getComputedStyle(button).outlineColor + ' ' + getComputedStyle(button).outlineWidth;
                    return [{tag: button.tagName.toLowerCase(), rest: rest, focused: focused, ring: ring}];
                JS)[0];

                fwrite(STDERR, "\nP-629 button at {$width}: ".json_encode($seen)."\n");
                $browser->screenshot("p629-button-{$width}");

                $this->assertSame('button', $seen['tag'], 'the finder really submits with a <button>, which is what the green rule caught');
                foreach (['rest' => $seen['rest'], 'focused' => $seen['focused']] as $state => $paint) {
                    // The green of P-618, in the two spellings a browser may answer with.
                    $this->assertStringNotContainsString('rgb(38, 95, 44)', $paint, "{$width}: the button is not green when {$state}");
                    $this->assertStringNotContainsString('rgb(63, 130, 55)', $paint, "{$width}: nor the lighter green of the same theme when {$state}");
                    // And it IS coral: more red than green, in every colour the paint names.
                    $colours = [];
                    preg_match_all('~rgba?\((\d+), (\d+), (\d+)~', $paint, $colours, PREG_SET_ORDER);
                    // `background-color` answers `rgba(0, 0, 0, 0)` when the paint is a gradient: that is the
                    // absence of a colour, not a colour, and it is not asked to be coral.
                    $painted = array_values(array_filter($colours, fn (array $c) => ! str_starts_with($c[0], 'rgba(0, 0, 0')));
                    $this->assertNotSame([], $painted, "{$width}: the button is painted at all when {$state}");
                    foreach ($painted as $colour) {
                        $this->assertGreaterThan((int) $colour[2], (int) $colour[1], "{$width}: {$state} is a coral, not a green ({$colour[0]})");
                    }
                }
                $this->assertStringNotContainsString('rgb(40, 115, 102)', $seen['ring'], "{$width}: and the ring is the theme's coral, not the kit's teal");
            }
        });
    }
}

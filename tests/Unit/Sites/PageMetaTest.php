<?php

namespace Tests\Unit\Sites;

use App\Modules\Sites\Seo\PageMeta;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * P-314: the title and description rules of the legacy `titlemask` plugin
 * (wa-apps/shop/plugins/titlemask/lib/shopTitlemask.plugin.php) and of the supreme theme
 * (index.head.html 50-65), one case per branch.
 *
 * Two legacy server tests are reproduced here as cases, not as a runner (the runners need the
 * production configuration): `tests/server/seo-titlemask-output.php` (the five title cases of
 * {@see self::legacyOutputCases()}) and `tests/server/seo-titlemask-clean.php` (masks of both
 * languages exist for product and category; no retired token; the "already says Kyiv" rule
 * exists). Both were run green (exit 0) on 2026-10-17 in the mandrivnyk/php:8.4 container.
 */
class PageMetaTest extends TestCase
{
    /**
     * seo-titlemask-output.php, `$cases`, verbatim: locale, the rental name, the expected title.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function legacyOutputCases(): array
    {
        return [
            'uk, name already says "в Києві"' => ['uk_UA', 'Зимовий спальник Alaska 450 в оренду в Києві', 'Зимовий спальник Alaska 450 в оренду в Києві | Mandrivnyk'],
            'uk, name without Kyiv' => ['uk_UA', 'Зимовий спальник Alaska 450 в оренду', 'Зимовий спальник Alaska 450 в оренду у Києві | Mandrivnyk'],
            'ru, name already says "в Киеве"' => ['ru_RU', 'Зимний спальник Alaska 450 в аренду в Киеве', 'Зимний спальник Alaska 450 в аренду в Киеве | Mandrivnyk'],
            'ru, name without Kyiv' => ['ru_RU', 'Зимний спальник Alaska 450 в аренду', 'Зимний спальник Alaska 450 в аренду в Киеве | Mandrivnyk'],
            'uk, padded name, inner spaces collapse' => ['uk_UA', '  Намет   Terra Incognita  ', 'Намет Terra Incognita у Києві | Mandrivnyk'],
        ];
    }

    #[DataProvider('legacyOutputCases')]
    public function test_the_product_title_cases_of_the_legacy_output_test(string $locale, string $name, string $expected): void
    {
        $this->assertSame($expected, PageMeta::product($locale, $name, 450, null, null)['title']);
    }

    /** seo-titlemask-clean.php: "Localized product/category masks are missing". */
    public function test_both_languages_have_a_mask_for_product_and_category(): void
    {
        foreach (['uk', 'ru'] as $locale) {
            $product = PageMeta::product($locale, 'NAME', 450, null, null);
            $category = PageMeta::category($locale, 'NAME', null, null);
            foreach ([$product['title'], $product['description'], $category['title'], $category['description']] as $text) {
                $this->assertStringContainsString('NAME', $text, "{$locale}: a mask is in force");
            }
        }
    }

    /** seo-titlemask-clean.php: "Legacy SEO token is still active". */
    public function test_no_retired_token_is_printed_or_written_in_the_source(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Modules/Sites/Seo/PageMeta.php');
        $printed = '';
        foreach (['uk', 'ru'] as $locale) {
            $printed .= implode(' ', PageMeta::product($locale, 'NAME', 450, null, null)).implode(' ', PageMeta::category($locale, 'NAME', null, null));
        }
        foreach (['≡', '✓', '➤', '➜', '【', 'Заходите!', 'в пункте проката'] as $token) {
            $this->assertStringNotContainsString($token, $source);
            $this->assertStringNotContainsString($token, $printed);
        }
    }

    public function test_the_ukrainian_masks_are_the_legacy_text_word_for_word(): void
    {
        $this->assertSame('Намет у Києві | Mandrivnyk', PageMeta::product('uk', 'Намет', 450, null, null)['title']);
        $this->assertSame(
            'Оренда Намет. Акція Weekend — прокат з п’ятниці до понеділка за 450 грн. Бронюйте онлайн або телефоном.',
            PageMeta::product('uk', 'Намет', 450, null, null)['description'],
        );
        $this->assertSame('Намети — оренда у Києві | Mandrivnyk', PageMeta::category('uk', 'Намети', null, null)['title']);
        $this->assertSame(
            'Намети в оренду у Києві. Актуальні ціни за 1–14 днів, акція Weekend, доставка по Україні та онлайн-бронювання.',
            PageMeta::category('uk', 'Намети', null, null)['description'],
        );
    }

    public function test_the_russian_masks_are_the_legacy_text_word_for_word(): void
    {
        $this->assertSame('Палатка в Киеве | Mandrivnyk', PageMeta::product('ru', 'Палатка', 450, null, null)['title']);
        $this->assertSame(
            'Аренда Палатка. Акция Weekend — прокат с пятницы до понедельника за 450 грн. Бронируйте онлайн или по телефону.',
            PageMeta::product('ru', 'Палатка', 450, null, null)['description'],
        );
        $this->assertSame('Палатки — аренда в Киеве | Mandrivnyk', PageMeta::category('ru', 'Палатки', null, null)['title']);
        $this->assertSame(
            'Палатки в аренду в Киеве. Актуальные цены на 1–14 дней, акция Weekend, доставка по Украине и удобное онлайн-бронирование.',
            PageMeta::category('ru', 'Палатки', null, null)['description'],
        );
    }

    public function test_step_one_an_own_value_wins_over_the_mask_in_both_languages(): void
    {
        $uk = PageMeta::category('uk', 'Намети', 'Оренда наметів (палаток) у Києві — ціни за добу | Mandrivnyk', 'Свій опис категорії, достатньо довгий, щоб тема нічого не додавала: намети, ціни, доставка по всій Україні та інше.');
        $this->assertSame('Оренда наметів (палаток) у Києві — ціни за добу | Mandrivnyk', $uk['title']);
        $this->assertStringStartsWith('Свій опис', $uk['description']);

        $ru = PageMeta::product('ru', 'Палатка', 450, 'Свой заголовок', 'Своё описание');
        $this->assertSame(['title' => 'Свой заголовок', 'description' => 'Своё описание'], $ru);
    }

    public function test_step_two_a_russian_own_value_on_a_ukrainian_page_gives_way_to_the_mask(): void
    {
        $russian = 'Аренда зимних спальников в Киеве для походов | Mandrivnyk';
        $meta = PageMeta::category('uk', 'Зимові спальники', $russian, 'Зимние спальники напрокат: сравнение по температуре комфорта и весу, паровая очистка после каждой аренды.');

        $this->assertSame('Зимові спальники — оренда у Києві | Mandrivnyk', $meta['title']);
        $this->assertStringStartsWith('Зимові спальники в оренду у Києві.', $meta['description']);
        // The same value on a Russian page is kept: the check is for Ukrainian pages only.
        $this->assertSame($russian, PageMeta::category('ru', 'Зимние спальники', $russian, null)['title']);
    }

    public function test_step_two_any_one_of_the_four_letters_keeps_the_own_value(): void
    {
        foreach (['і', 'ї', 'є', 'ґ', 'І'] as $letter) {
            $own = "Заголовок {$letter} слово";
            $this->assertSame($own, PageMeta::product('uk', 'Намет', 450, $own, null)['title'], $letter);
        }
        // Ukrainian text without any of the four (and a Russian text) does not qualify.
        $this->assertSame('Намет у Києві | Mandrivnyk', PageMeta::product('uk', 'Намет', 450, 'Намет на прокат', null)['title']);
    }

    public function test_empty_means_phps_empty_a_zero_string_and_an_empty_string_but_not_a_space(): void
    {
        $this->assertSame('Намет у Києві | Mandrivnyk', PageMeta::product('uk', 'Намет', 450, '0', null)['title']);
        $this->assertSame('Намет у Києві | Mandrivnyk', PageMeta::product('uk', 'Намет', 450, '', null)['title']);
        $this->assertSame(' ', PageMeta::product('ru', 'Намет', 450, ' ', null)['title'], 'a blank own value is not empty in legacy');
    }

    public function test_an_empty_name_switches_to_the_product_mask_and_a_missing_price_changes_the_description(): void
    {
        $this->assertSame('у Києві | Mandrivnyk', PageMeta::product('uk', '', 450, null, null)['title']);

        $noPrice = PageMeta::product('uk', 'Намет', null, null, null)['description'];
        $this->assertSame('Намет у Києві з доставкою по Україні. Актуальна ціна, замовлення онлайн або телефоном.', $noPrice);
        $this->assertSame(
            'Палатка в Киеве с доставкой по Украине. Актуальная цена, заказ онлайн или по телефону.',
            PageMeta::product('ru', 'Палатка', null, null, null)['description'],
        );
    }

    public function test_a_zero_price_is_printed_as_zero_like_legacy_does(): void
    {
        $this->assertStringContainsString('за 0 грн.', PageMeta::product('uk', 'Намет', 0, null, null)['description']);
    }

    public function test_the_theme_adds_its_sentence_to_a_short_category_description_only(): void
    {
        $short = PageMeta::category('uk', 'Чохли', null, 'Прокат чохлів, доступні ціни.');
        $this->assertSame('Прокат чохлів, доступні ціни.. Оренда туристичного спорядження у Києві з доставкою по Україні. Ціни, характеристики та онлайн-бронювання.', $short['description']);

        $ru = PageMeta::category('ru', 'Чехлы', null, 'Прокат чехлов');
        $this->assertSame('Прокат чехлов. Аренда туристического снаряжения в Киеве с доставкой по Украине. Цены, характеристики и онлайн-бронирование.', $ru['description']);

        $exactlyHundred = str_repeat('і', 100);
        $this->assertSame($exactlyHundred, PageMeta::category('uk', 'Чохли', null, $exactlyHundred)['description']);
        $this->assertStringEndsWith('.', PageMeta::category('uk', 'Чохли', null, str_repeat('і', 99))['description']);
        $this->assertStringContainsString('Оренда туристичного', PageMeta::category('uk', 'Чохли', null, str_repeat('і', 99))['description']);
    }

    public function test_a_product_description_gets_no_theme_sentence(): void
    {
        $this->assertSame('Коротко і ясно', PageMeta::product('uk', 'Намет', 450, null, 'Коротко і ясно')['description']);
    }

    public function test_a_static_page_without_title_or_description_of_its_own_speaks_the_page_mask_in_each_language(): void
    {
        $this->assertSame(
            ['title' => 'Контакти | Mandrivnyk', 'description' => 'Контакти. Умови оренди туристичного спорядження Mandrivnyk у Києві та доставка по Україні.'],
            PageMeta::staticPage('uk', 'Контакти', '', null),
        );
        $this->assertSame(
            ['title' => 'Контакты | Mandrivnyk', 'description' => 'Контакты. Условия аренды туристического снаряжения Mandrivnyk в Киеве и доставка по Украине.'],
            PageMeta::staticPage('ru', 'Контакты', '', ''),
        );
    }

    public function test_a_static_page_title_equal_to_the_name_is_no_title_of_its_own(): void
    {
        // Legacy `titlePage()` asks `name == title`: the framework fills an empty title with the name.
        $this->assertSame('Гарантія | Mandrivnyk', PageMeta::staticPage('uk', 'Гарантія', 'Гарантія', null)['title']);
    }

    public function test_a_static_pages_own_values_are_kept_and_a_russian_one_is_kept_on_a_ukrainian_page(): void
    {
        $own = PageMeta::staticPage('uk', 'FAQ', 'FAQ - питання | Mandrivnyk', 'Свій опис');
        $this->assertSame(['title' => 'FAQ - питання | Mandrivnyk', 'description' => 'Свій опис'], $own);

        // `titlePage()` does not call `needsUkrainianFallback()`, unlike the product and the category.
        $this->assertSame(['title' => 'Свой заголовок', 'description' => 'Своё описание'], PageMeta::staticPage('uk', 'FAQ', 'Свой заголовок', 'Своё описание'));
        // PHP `empty('0')`.
        $this->assertSame('Контакти | Mandrivnyk', PageMeta::staticPage('uk', 'Контакти', '0', '0')['title']);
    }

    public function test_page_two_cuts_at_a_word_and_ends_with_the_page_number(): void
    {
        $own = str_repeat('сліво ', 40); // 240 characters, with a Ukrainian letter so the own value counts
        $uk = PageMeta::category('uk', 'Чохли', null, $own, 2)['description'];
        $this->assertStringEndsWith(' — Сторінка 2.', $uk);
        $body = mb_substr($uk, 0, -mb_strlen(' — Сторінка 2.'));
        $this->assertLessThanOrEqual(140, mb_strlen($body));
        $this->assertStringEndsWith('сліво', $body, 'no word is broken');

        $this->assertStringEndsWith(' — Страница 3.', PageMeta::category('ru', 'Чехлы', null, $own, 3)['description']);
        $this->assertStringNotContainsString('Сторінка', PageMeta::category('uk', 'Чохли', null, $own, 1)['description']);
    }
}

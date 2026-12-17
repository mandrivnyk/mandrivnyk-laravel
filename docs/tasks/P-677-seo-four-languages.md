# P-677: SEO на чотири мови (hreflang, sitemap, canonical)

```
ID:           P-677
Назва:        hreflang, sitemap і мета на чотири мови; українська — дефолт і x-default
Ярлик:        SEO 4 мови
Мета:         Під чотиримовну вітрину (P-676) розширити hreflang, sitemap і per-page мета на uk/ru/de/en,
              дотримавши юр. вимоги: українська за замовчуванням і не менша за обсягом.
Вид:          функція
Віха:         вітрина
Контекст:     docs/decisions/0041-four-languages.md (юр. дефолт); app/Modules/Sites/Seo/PageMeta.php,
              HomeJsonLd.php, BlogPostPair.php, BlogPostJsonLd.php; Sites/Console/Commands/SitesSitemapVerifyCommand.php;
              docs/tasks/P-676 (маршрути + uk-fallback).
Межі:         ЛИШЕ SEO-метадані для 4 мов. НЕ міняти маршрути (P-676), НЕ контент.
              Ключове: сторінка, яка за P-676 показує uk-fallback (бо de/en перекладу нема), — це НЕ окрема
              de/en-сторінка для індексації.
Готово, коли: перелік нижче
Виконавець:   porter, sonnet
Залежності:   P-676
Статус:       todo
Після картки:
```

## Що робимо
- hreflang на сторінці перелічує лише мови з РЕАЛЬНИМ перекладом (uk завжди; ru/de/en — де є) + `x-default` = uk.
- Сторінка під de/en-URL, що показує uk-fallback (P-676), НЕ отримує власної de/en-альтернативи в hreflang
  і НЕ потрапляє в sitemap як de/en; її `canonical` вказує на українську (кореневу) версію — щоб не плодити
  дубль-контент.
- sitemap містить лише фактично перекладені de/en-URL. `SitesSitemapVerifyCommand` оновити під 4 мови.

## Чого НЕ робимо
- НЕ додавати в sitemap/hreflang сторінки без справжнього перекладу. НЕ чіпати маршрути (P-676), контент, адмінку.

## Як перевірити
- `php artisan test` + sitemap-verify зелені.
- Функційний: сторінка з реальним de й en → hreflang містить uk/ru/de/en, x-default=uk, у sitemap є її de/en-URL.
  Сторінка без de (uk-fallback) → у hreflang без de, canonical на uk-версію, у sitemap без de-URL.

## Перевірка власником
- У вихідному коді сторінки товару з повним перекладом: hreflang має всі наявні версії, x-default — українська.
  Для товару #60 (поки без de/en): під /de/ canonical вказує на українську версію, а не на сам /de/-URL;
  sitemap не містить його de/en-адрес.

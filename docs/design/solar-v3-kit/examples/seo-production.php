<?php
// Add in the real home controller AFTER loading all other page data.
// Use the actual production URL; do not derive canonicals from arbitrary query strings.
$homeUrl = rtrim(config('app.url'), '/') . '/';
$data['seo'] = [
    'title' => 'Прокат туристичного спорядження — Mandrivnyk | Буча, доставка Україною',
    'description' => 'Намети, спальники, рюкзаки та готові комплекти напрокат. Тарифи за термінами оренди, самовивіз у Бучі та доставка Новою поштою по Україні.',
    'robots' => app()->environment('production') ? 'index, follow' : 'noindex, follow',
    'canonical' => $homeUrl,
    'image' => asset('vendor/mandrivnyk-home/hero.webp'),
    // Add actual existing translated pages only, reciprocal links on both versions.
    'alternates' => [],
];
$data['structuredData'] = [
    '@context' => 'https://schema.org',
    '@graph' => [
        [
            '@type' => 'Organization', '@id' => $homeUrl . '#organization',
            'name' => 'Mandrivnyk', 'url' => $homeUrl,
            'telephone' => '+380936624936', 'email' => 'shop@mandrivnyk.kiev.ua',
        ],
        [
            '@type' => 'WebSite', '@id' => $homeUrl . '#website',
            'url' => $homeUrl, 'name' => 'Mandrivnyk', 'inLanguage' => 'uk',
            'publisher' => ['@id' => $homeUrl . '#organization'],
        ],
    ],
];
// Pass $data to view('mandrivnyk-home.home', $data).
// Product/Offer data belongs to real product pages. Do not publish sample ratings or offers.

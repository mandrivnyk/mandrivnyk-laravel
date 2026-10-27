<?php

namespace App\Modules\Suppliers\PriceList\Source;

/**
 * P-487: finding the price list's link on a supplier's HTML page, carried over from
 * `shopStocksyncFetcher::findFileLink()` and `absoluteUrl()`. Some suppliers (Terra's dealer section)
 * answer the source url with a PAGE, and the file is a link on it.
 *
 * The legacy's two rules are kept: without a pattern, links to .xls/.xlsx/.yml/.xml are taken and the
 * one containing «rest» wins (Terra's file is «terra-rest-….xls»); with a pattern, it is a substring
 * or a regex (`~…~`, `/…/`) from the profile's `auth_extra.link_pattern`.
 */
class FileLink
{
    public static function find(string $html, string $baseUrl, string $pattern = ''): string
    {
        if (! preg_match_all('~href\s*=\s*["\']?([^"\'\s>]+)~i', $html, $matches)) {
            return '';
        }
        $hrefs = [];
        foreach ($matches[1] as $href) {
            $href = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
            if ($href !== '' && ! isset($hrefs[$href])) {
                $hrefs[$href] = true;
            }
        }
        $hrefs = array_keys($hrefs);

        $pattern = trim($pattern);
        if ($pattern !== '') {
            // A regex when it starts with ~ or / and that delimiter appears again (the closing one).
            $delimiter = $pattern[0];
            $isRegex = ($delimiter === '~' || $delimiter === '/') && strrpos($pattern, $delimiter) > 0;
            foreach ($hrefs as $href) {
                $hit = $isRegex ? @preg_match($pattern, $href) : mb_stripos($href, $pattern) !== false;
                if ($hit) {
                    return self::absolute($href, $baseUrl);
                }
            }

            return '';
        }

        $spreadsheets = array_values(array_filter($hrefs, fn (string $href): bool => (bool) preg_match('~\.(xlsx?|yml|xml)($|\?)~i', $href)));
        if ($spreadsheets === []) {
            return '';
        }
        foreach ($spreadsheets as $href) {
            if (mb_stripos($href, 'rest') !== false) {
                return self::absolute($href, $baseUrl);
            }
        }

        return self::absolute($spreadsheets[0], $baseUrl);
    }

    public static function absolute(string $href, string $base): string
    {
        if (preg_match('~^https?://~i', $href)) {
            return $href;
        }
        $parts = parse_url($base);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return $href;
        }
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($href, '//')) {
            return $parts['scheme'].':'.$href;
        }
        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }
        $directory = isset($parts['path']) ? preg_replace('~/[^/]*$~', '/', $parts['path']) : '/';
        if ($directory === '' || $directory[0] !== '/') {
            $directory = '/';
        }

        return $origin.$directory.$href;
    }
}

<?php

namespace App\Modules\Sites\Support;

/**
 * P-305: the page links under a listing - a port of legacy's `{wa_pagination}`
 * (wa-system/vendors/smarty-plugins/function.wa_pagination.php) with its defaults (`nb` = 1,
 * arrows `←` `→`).
 *
 * The first page has no `page` parameter, every other has `?page=N`; the visitor's other query
 * parameters survive (`http_build_query`, so they are encoded). Nothing is returned for fewer
 * than two pages.
 */
final class PageLinks
{
    /**
     * @param  array<string, mixed>  $query  the request's query, `page` included (it is dropped here)
     * @return list<array{label: string, url: ?string, selected: bool}> `url` is null for the ellipsis
     */
    public static function for(int $total, int $page, string $path, array $query): array
    {
        if ($total < 2) {
            return [];
        }

        unset($query['page']);
        $params = http_build_query($query);
        $page = max(1, $page);
        $nb = 1;
        $n = 1;
        $items = [];

        if ($page > 1) {
            $items[] = [
                'label' => '←',
                'url' => $path.($page === 2 ? ($params !== '' ? '?'.$params : '') : '?page='.($page - 1).($params !== '' ? '&'.$params : '')),
                'selected' => false,
            ];
        }

        $p = 1;
        while ($p <= $total) {
            if ($p > $nb && ($total - $p) > $nb && abs($page - $p) > $n && ($p < $page ? ($page - $n - $p > 1) : ($total - $nb > $p))) {
                $p = $p < $page ? $page - $n : $total - $nb + 1;
                $items[] = ['label' => '...', 'url' => null, 'selected' => false];
            } else {
                $items[] = [
                    'label' => (string) $p,
                    'url' => $path.($p === 1 ? ($params !== '' ? '?'.$params : '') : '?page='.$p.($params !== '' ? '&'.$params : '')),
                    'selected' => $p === $page,
                ];
                $p++;
            }
        }

        if ($page < $total) {
            $items[] = ['label' => '→', 'url' => $path.'?page='.($page + 1).($params !== '' ? '&'.$params : ''), 'selected' => false];
        }

        return $items;
    }
}

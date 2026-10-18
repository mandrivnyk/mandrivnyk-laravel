<?php

namespace App\Modules\Sites\Console\Commands;

use App\Modules\Sites\Support\RetiredHiddenProductAddresses;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * P-357: asks the storefront, in this process and in both languages, for the address of EVERY hidden
 * product - the ones we have (a row, `is_published = 0`, with a `legacy_id`) and the ones on the
 * frozen list - and checks that each answers one 301 and that the target answers 200.
 *
 * For the products we have, the expected target is the rule itself: their own category when it is
 * active, else the catalogue root. For the list, it is the list's category. Reads the database the
 * application is configured with and writes nothing. Exits non-zero on any miss.
 */
class SitesHiddenProductsVerifyCommand extends Command
{
    protected $signature = 'sites:hidden-products:verify';

    protected $description = 'Ask every hidden-product address (ours and the frozen list) and its target';

    public function handle(Kernel $kernel): int
    {
        $root = 'http://'.config('sites.prokat.host');
        $ask = fn (string $path) => $kernel->handle(Request::create($root.$path, 'GET'));
        $catalogue = (string) config('sites.prokat.retired_categories_target');

        $ours = DB::table('catalogue_products as p')
            ->leftJoin('catalogue_categories as c', fn ($j) => $j->on('c.id', '=', 'p.catalogue_category_id')->where('c.is_active', 1))
            ->whereNotNull('p.legacy_id')->where('p.is_published', 0)
            ->orderBy('p.legacy_id')
            ->get(['p.legacy_id as legacy_id', 'p.slug as slug', 'c.slug as category_slug'])
            ->map(fn ($r) => [$r->slug, $r->category_slug ?? $catalogue])
            ->all();
        $listed = [];
        foreach (RetiredHiddenProductAddresses::all() as $slug => $target) {
            $listed[] = [(string) $slug, $target];
        }

        $failed = false;
        foreach (['ours' => $ours, 'list' => $listed] as $group => $rows) {
            foreach (['uk' => '', 'ru' => '/ru'] as $lang => $prefix) {
                $ok = 0;
                $own = 0;
                $toRoot = 0;
                $bad = [];
                foreach ($rows as [$slug, $target]) {
                    $first = $ask($prefix.'/product/'.rawurlencode($slug).'/');
                    $want = $root.$prefix.'/category/'.$target.'/';
                    $second = $first->getStatusCode() === 301 ? $ask(substr((string) $first->headers->get('Location'), strlen($root))) : null;
                    if ($first->getStatusCode() === 301 && $first->headers->get('Location') === $want && $second?->getStatusCode() === 200) {
                        $ok++;
                        $target === $catalogue ? $toRoot++ : $own++;
                    } else {
                        $bad[] = $slug.' -> '.$first->getStatusCode().' '.$first->headers->get('Location').' / '.($second?->getStatusCode() ?? '-');
                    }
                }
                $this->line(sprintf('%-4s %s: %d addresses, %d answer one 301 and then 200 (own category %d, catalogue root %d)', $group, $lang, count($rows), $ok, $own, $toRoot));
                foreach ($bad as $line) {
                    $this->line('  BAD '.$line);
                }
                $failed = $failed || $bad !== [];
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

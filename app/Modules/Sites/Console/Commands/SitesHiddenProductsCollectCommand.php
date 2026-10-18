<?php

namespace App\Modules\Sites\Console\Commands;

use App\Modules\Rental\Etl\LegacyAddressKey;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * P-357: collects, ONCE, the named list of hidden legacy products that we do not import
 * (`RetiredHiddenProductAddresses`). Reads the legacy database (`legacy_prokat`) and our
 * catalogue; writes nothing to either. Without `--write` it only prints the plan; with it, it
 * rewrites the block between `BEGIN LIST` and `END LIST` of the class and nothing else.
 *
 * The rule, from `redirectHiddenProduct()` (`shopProkat.plugin.php`, lines 881-893): the product's
 * own category when it gives an address (`categoryUrl()`: active), else the catalogue root. Here
 * "gives an address" also means: the category exists in OUR catalogue and the storefront answers it
 * with 200 (asked in this process); otherwise the target is the catalogue root, which must answer
 * 200 as well - if it does not, the command stops.
 *
 * Products we have (a row with their `legacy_id`) are not on the list: they are served by
 * `ProductController::retired()`.
 */
class SitesHiddenProductsCollectCommand extends Command
{
    protected $signature = 'sites:hidden-products:collect {--write : Rewrite the list in RetiredHiddenProductAddresses}';

    protected $description = 'Collect the list of hidden legacy products that are not imported, with the category each address leads to';

    public function handle(Kernel $kernel): int
    {
        $root = 'http://'.config('sites.prokat.host');
        $ask = fn (string $path) => $kernel->handle(Request::create($root.$path, 'GET'))->getStatusCode();
        $catalogue = (string) config('sites.prokat.retired_categories_target');
        if ($ask('/category/'.rawurlencode($catalogue).'/') !== 200) {
            $this->components->error("The catalogue root {$catalogue} does not answer 200 here; nothing collected.");

            return self::FAILURE;
        }

        $have = DB::table('catalogue_products')->whereNotNull('legacy_id')->pluck('legacy_id')->flip();
        $hidden = DB::connection('legacy_prokat')->select(
            'select p.id, p.url, p.category_id, c.url as category_url, c.status as category_status '
            .'from shop_product p left join shop_category c on c.id = p.category_id where p.status = 0 order by p.id'
        );
        $ours = DB::table('catalogue_categories')->get()->keyBy('legacy_id');

        $list = [];
        $own = 0;
        $reasons = ['no category' => 0, 'category not active in legacy' => 0, 'not in our catalogue' => 0, 'not active here' => 0, 'does not answer 200' => 0];
        $weHave = 0;
        foreach ($hidden as $row) {
            if ($have->has($row->id)) {
                $weHave++;

                continue;
            }
            $target = $catalogue;
            if (! $row->category_id) {
                $reasons['no category']++;
            } elseif ((int) $row->category_status !== 1) {
                $reasons['category not active in legacy']++;
            } elseif (! ($mine = $ours->get($row->category_id))) {
                $reasons['not in our catalogue']++;
            } elseif (! $mine->is_active) {
                $reasons['not active here']++;
            } elseif ($ask('/category/'.rawurlencode($mine->slug).'/') !== 200) {
                $reasons['does not answer 200']++;
            } else {
                $target = $mine->slug;
                $own++;
            }
            $list[(string) $row->url] = $target;
        }

        $keys = [];
        foreach (array_keys($list) as $slug) {
            $keys[LegacyAddressKey::of((string) $slug)][] = $slug;
        }
        $clashes = array_filter($keys, fn (array $slugs) => count($slugs) > 1);
        // Two slugs that share a key and a target are one entry to the lookup; a different target would be ambiguous.
        $ambiguous = array_filter($clashes, fn (array $slugs) => count(array_unique(array_map(fn ($slug) => $list[$slug], $slugs))) > 1);

        $this->line('hidden products in legacy: '.count($hidden).'; we have a row for: '.$weHave.'; on the list: '.count($list));
        $this->line("own category: {$own}; catalogue root ({$catalogue}): ".(count($list) - $own));
        foreach ($reasons as $reason => $n) {
            $this->line("  root because {$reason}: {$n}");
        }
        $this->line('distinct keys: '.count($keys).'; slugs sharing a key: '.count($clashes));
        foreach ($clashes as $key => $slugs) {
            $this->line("  SHARED KEY {$key}: ".implode(' | ', $slugs).(isset($ambiguous[$key]) ? '  AMBIGUOUS' : '  (same target)'));
        }
        if ($ambiguous !== []) {
            return self::FAILURE;
        }

        if (! $this->option('write')) {
            return self::SUCCESS;
        }

        $file = app_path('Modules/Sites/Support/RetiredHiddenProductAddresses.php');
        $source = (string) file_get_contents($file);
        // P-365: a set of slugs, and a category only where it is the product's OWN; the root is the rule, not a column.
        $body = "    // BEGIN LIST (written by sites:hidden-products:collect)\n    private const SLUGS = [\n";
        foreach (array_keys($list) as $slug) {
            $body .= '        '.$this->literal((string) $slug).",\n";
        }
        $body .= "    ];\n\n    private const OWN_CATEGORY = [\n";
        foreach ($list as $slug => $target) {
            if ($target !== $catalogue) {
                $body .= '        '.$this->literal((string) $slug).' => '.$this->literal($target).",\n";
            }
        }
        $body .= "    ];\n    // END LIST";
        $new = preg_replace('~    // BEGIN LIST.*?// END LIST~s', str_replace(['\\', '$'], ['\\\\', '\\$'], $body), $source, 1, $count);
        if ($count !== 1) {
            $this->components->error('Markers not found in the class.');

            return self::FAILURE;
        }
        file_put_contents($file, $new);
        $this->line('written: '.count($list).' entries');

        return self::SUCCESS;
    }

    /** A PHP string literal that survives any editor: ASCII as is, everything else as a \u{...} escape. */
    private function literal(string $value): string
    {
        if (preg_match('/^[ -~]*$/', $value) === 1) {
            return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
        }
        $out = '';
        foreach (mb_str_split($value, 1, 'UTF-8') as $char) {
            $code = mb_ord($char, 'UTF-8');
            $out .= match (true) {
                $char === '\\' || $char === '"' || $char === '$' => '\\'.$char,
                $code >= 32 && $code < 127 => $char,
                default => sprintf('\\u{%04X}', $code),
            };
        }

        return '"'.$out.'"';
    }
}

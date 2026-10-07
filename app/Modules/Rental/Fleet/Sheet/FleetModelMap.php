<?php

namespace App\Modules\Rental\Fleet\Sheet;

use RuntimeException;

/**
 * P-126: the file that remembers which catalogue product a sheet model is.
 *
 * Columns: `sheet`, `model`, `product_id`, `candidate`. `product_id` is the owner's decision and
 * is never written here. `candidate` is the machine's hint and is never read as a decision.
 * Lines starting with `#` are comments. Several models may name one product; their units add up.
 *
 * The file is only ever extended: rows already present are kept byte for byte, so the diff of a
 * commit shows exactly who decided what.
 */
class FleetModelMap
{
    public const HEADER = "sheet\tmodel\tproduct_id\tcandidate";

    /**
     * @return array<string,array{sheet:string,model:string,product_id:?int,candidate:string}> keyed by "sheet\tmodel"
     */
    public function read(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Model map not found or unreadable: {$path}");
        }
        $rows = [];
        $header = null;
        foreach (preg_split('/\r\n|\n|\r/', (string) file_get_contents($path)) as $n => $line) {
            if (trim($line) === '' || str_starts_with($line, '#')) {
                continue;
            }
            if ($header === null) {
                $header = explode("\t", $line);
                foreach (['sheet', 'model', 'product_id', 'candidate'] as $need) {
                    if (! in_array($need, $header, true)) {
                        throw new RuntimeException("Not a model map: column `{$need}` is missing.");
                    }
                }

                continue;
            }
            $cells = array_pad(explode("\t", $line), count($header), '');
            $r = array_combine($header, array_slice($cells, 0, count($header)));
            $id = trim($r['product_id']);
            if ($id !== '' && (! ctype_digit($id) || (int) $id === 0)) {
                throw new RuntimeException('Model map line '.($n + 1).": `product_id` is not a product id for {$r['model']}.");
            }
            $key = $r['sheet']."\t".trim($r['model']);
            if (isset($rows[$key])) {
                throw new RuntimeException('Model map line '.($n + 1).": {$r['model']} appears twice; the owner's decision would be ambiguous.");
            }
            $rows[$key] = ['sheet' => $r['sheet'], 'model' => trim($r['model']), 'product_id' => $id === '' ? null : (int) $id, 'candidate' => trim($r['candidate'])];
        }

        return $rows;
    }

    /** @return array<string,int> "sheet\tmodel" => product_id, filled rows only */
    public function decisions(array $rows): array
    {
        $out = [];
        foreach ($rows as $key => $r) {
            if ($r['product_id'] !== null) {
                $out[$key] = $r['product_id'];
            }
        }

        return $out;
    }

    /**
     * Appends rows for models the file does not have yet. Existing bytes are not rewritten.
     *
     * @param  list<array{sheet:string,model:string,candidate:string}>  $missing
     */
    public function append(string $path, array $missing): int
    {
        if ($missing === []) {
            return 0;
        }
        $existing = is_file($path) ? (string) file_get_contents($path) : '';
        $add = '';
        if (trim($existing) === '' || ! $this->hasHeader($existing)) {
            $add .= ($existing !== '' && ! str_ends_with($existing, "\n") ? "\n" : '').self::HEADER."\n";
        } elseif (! str_ends_with($existing, "\n")) {
            $add .= "\n";
        }
        foreach ($missing as $m) {
            $add .= "{$m['sheet']}\t{$m['model']}\t\t{$m['candidate']}\n";
        }
        file_put_contents($path, $add, FILE_APPEND);

        return count($missing);
    }

    private function hasHeader(string $text): bool
    {
        foreach (preg_split('/\r\n|\n|\r/', $text) as $line) {
            if (trim($line) !== '' && ! str_starts_with($line, '#')) {
                return true;
            }
        }

        return false;
    }
}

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

    /**
     * P-133: writes the owner's decisions from the screen into the same file.
     *
     * Only the `product_id` cell of a row that is still empty is touched; every other byte of
     * the file (the comment header, the order, the candidates, rows already decided) stays as it
     * was. A row that is filled by now is not overwritten, whoever filled it. A model the file
     * does not have yet is appended with an empty candidate.
     *
     * @param  array<string,int>  $decisions  "sheet\tmodel" => product_id
     * @return array{written:list<string>,kept:list<string>,appended:list<string>} keys of "sheet\tmodel"
     */
    public function assign(string $path, array $decisions): array
    {
        $out = ['written' => [], 'kept' => [], 'appended' => []];
        if ($decisions === []) {
            return $out;
        }
        $fh = fopen($path, 'c+');
        if ($fh === false || ! flock($fh, LOCK_EX)) {
            throw new RuntimeException("Model map not writable: {$path}");
        }
        try {
            $text = (string) stream_get_contents($fh);
            $lines = explode("\n", $text);
            $header = null;
            $pending = $decisions;
            foreach ($lines as $i => $line) {
                if (trim($line) === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if ($header === null) {
                    $header = explode("\t", rtrim($line, "\r"));
                    if (array_diff(['sheet', 'model', 'product_id', 'candidate'], $header) !== []) {
                        throw new RuntimeException('Not a model map: a column is missing.');
                    }

                    continue;
                }
                $cr = str_ends_with($line, "\r") ? "\r" : '';
                $cells = explode("\t", $cr === '' ? $line : substr($line, 0, -1));
                $cells = array_pad($cells, count($header), '');
                $key = $cells[array_search('sheet', $header, true)]."\t".trim($cells[array_search('model', $header, true)]);
                if (! isset($pending[$key])) {
                    continue;
                }
                $col = array_search('product_id', $header, true);
                if (trim($cells[$col]) !== '') {
                    $out['kept'][] = $key;
                } else {
                    $cells[$col] = (string) $pending[$key];
                    $lines[$i] = implode("\t", $cells).$cr;
                    $out['written'][] = $key;
                }
                unset($pending[$key]);
            }
            if ($header === null) {
                throw new RuntimeException('Not a model map: no header row.');
            }
            $text = implode("\n", $lines);
            if ($pending !== []) {
                $text .= ($text !== '' && ! str_ends_with($text, "\n") ? "\n" : '');
                foreach ($pending as $key => $id) {
                    [$sheet, $model] = explode("\t", $key, 2);
                    $text .= "{$sheet}\t{$model}\t{$id}\t\n";
                    $out['appended'][] = $key;
                }
            }
            if ($out['written'] !== [] || $out['appended'] !== []) {
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, $text);
            }
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }

        return $out;
    }

    /**
     * P-135: changes or clears a decision that is already in the file, and says what it did.
     *
     * Same writer discipline as assign(): only the `product_id` cell of the named row is replaced;
     * the comment header, the order of the rows, the candidates and the line endings stay as they
     * were, and nothing is written when nothing changed. A change names what the person saw
     * (`from`): if the file holds something else by now the row is a conflict and is left alone,
     * so that a decision made in the meantime is never overwritten unseen. `to = null` clears the
     * cell: "no decision". The candidate is never put in its place.
     *
     * @param  array<string,array{from:?int,to:?int}>  $changes  "sheet\tmodel" => change
     * @return array{written:list<string>,cleared:list<string>,appended:list<string>,unchanged:list<string>,conflict:array<string,?int>,missing:list<string>}
     *                                                                                                                                                        `conflict` maps the key to the value the file holds now (null: the row is empty now)
     */
    public function change(string $path, array $changes): array
    {
        $out = ['written' => [], 'cleared' => [], 'appended' => [], 'unchanged' => [], 'conflict' => [], 'missing' => []];
        if ($changes === []) {
            return $out;
        }
        $fh = fopen($path, 'c+');
        if ($fh === false || ! flock($fh, LOCK_EX)) {
            throw new RuntimeException("Model map not writable: {$path}");
        }
        try {
            $lines = explode("\n", (string) stream_get_contents($fh));
            $header = null;
            $pending = $changes;
            $dirty = false;
            foreach ($lines as $i => $line) {
                if (trim($line) === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if ($header === null) {
                    $header = explode("\t", rtrim($line, "\r"));
                    if (array_diff(['sheet', 'model', 'product_id', 'candidate'], $header) !== []) {
                        throw new RuntimeException('Not a model map: a column is missing.');
                    }

                    continue;
                }
                $cr = str_ends_with($line, "\r") ? "\r" : '';
                $cells = array_pad(explode("\t", $cr === '' ? $line : substr($line, 0, -1)), count($header), '');
                $key = $cells[array_search('sheet', $header, true)]."\t".trim($cells[array_search('model', $header, true)]);
                if (! isset($pending[$key])) {
                    continue;
                }
                $col = array_search('product_id', $header, true);
                $now = trim($cells[$col]) === '' ? null : (int) trim($cells[$col]);
                ['from' => $from, 'to' => $to] = $pending[$key];
                unset($pending[$key]);
                if ($now === $to) {
                    $out['unchanged'][] = $key;
                } elseif ($now !== $from) {
                    $out['conflict'][$key] = $now;
                } else {
                    $cells[$col] = $to === null ? '' : (string) $to;
                    $lines[$i] = implode("\t", $cells).$cr;
                    $out[$to === null ? 'cleared' : 'written'][] = $key;
                    $dirty = true;
                }
            }
            if ($header === null) {
                throw new RuntimeException('Not a model map: no header row.');
            }
            $text = implode("\n", $lines);
            foreach ($pending as $key => ['from' => $from, 'to' => $to]) {
                if ($to === null) {
                    $out['missing'][] = $key;

                    continue;
                }
                if ($from !== null) {
                    $out['conflict'][$key] = null;

                    continue;
                }
                [$sheet, $model] = explode("\t", $key, 2);
                $text .= ($text !== '' && ! str_ends_with($text, "\n") ? "\n" : '')."{$sheet}\t{$model}\t{$to}\t\n";
                $out['appended'][] = $key;
                $dirty = true;
            }
            if ($dirty) {
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, $text);
            }
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }

        return $out;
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

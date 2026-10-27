<?php

namespace App\Modules\Suppliers\Console\Commands;

use App\Modules\Suppliers\Etl\LegacySupplierPresetRepository;
use App\Modules\Suppliers\Etl\SupplierPresetImport;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-514: brings the legacy's supplier profiles into `stock_sync_suppliers`, without their
 * credentials.
 *
 * A dry run by default (P-489's habit), and `--apply` names the database and asks before it writes,
 * because «відсутність змінної не є наміром» (CLAUDE.md). Two different switches on purpose, and the
 * difference is worth reading: `--overwrite` decides whether an EXISTING profile is overwritten,
 * `--yes` only skips the question. P-515 settled the vocabulary after `--force` was found carrying
 * both meanings in two commands of this one module: the word is out of use, because people type it
 * WITHOUT reading the help, and a disagreement in it costs more than in any other word.
 * `--verify` is the reconciliation every ETL
 * command here carries: counts from both sides and the cyrillic compared with `LIKE BINARY`, since
 * the legacy's collation holds `Ñ` equal to `N`.
 *
 * NOTHING THIS COMMAND PRINTS IS A CREDENTIAL, and that includes `source_url`: CLAUDE.md names it
 * among the live third-party values in this very table, so the output says WHETHER a profile has a
 * source, never what it is.
 */
class SuppliersPresetsImportCommand extends Command
{
    protected $signature = 'suppliers:presets:import
        {--apply : write; without it nothing is written}
        {--overwrite : also update profiles that already exist (their credentials are kept)}
        {--yes : do not ask for confirmation; for a scheduled or scripted run}
        {--verify : reconcile what is here against the legacy}';

    protected $description = 'Перенести профілі постачальників із легасі (без облікових даних)';

    public function handle(LegacySupplierPresetRepository $legacy): int
    {
        try {
            $rows = $legacy->presets();
        } catch (\Throwable $broken) {
            $this->error('Легасі-база не відповідає. Підніміть її: docker compose --profile legacy up -d legacy-db');
            $this->line($broken->getMessage());

            return self::FAILURE;
        }

        $database = DB::connection()->getDatabaseName();
        $apply = (bool) $this->option('apply');
        $overwrite = (bool) $this->option('overwrite');

        $this->line('легасі:   '.$rows->count().' профілів у prokat.shop_stocksync_supplier');
        $this->line('тут:      '.StockSyncSupplier::count().' профілів у '.$database);
        $this->newLine();

        $plan = SupplierPresetImport::run($rows, apply: false, force: $overwrite);
        $this->table(
            ['код', 'назва', 'увімкн.', 'джерело', 'вхід', 'брендів', 'що буде'],
            $rows->map(function (object $row) use ($plan) {
                $code = (string) $row->code;
                $brands = json_decode((string) ($row->brands ?? '[]'), true);

                return [
                    $code,
                    (string) $row->name,
                    $row->enabled ? 'так' : 'ні',
                    // The kind of source, never the address.
                    (string) $row->source_type.(trim((string) $row->source_url) !== '' ? ' (адреса є)' : ''),
                    (string) $row->auth_type,
                    is_array($brands) ? count($brands) : 0,
                    in_array($code, $plan['create'], true) ? 'створити'
                        : (in_array($code, $plan['update'], true) ? 'оновити' : 'не чіпати'),
                ];
            })->all()
        );

        $this->line('створити:   '.count($plan['create']).($plan['create'] === [] ? '' : '  ('.implode(', ', $plan['create']).')'));
        $this->line('оновити:    '.count($plan['update']).($plan['update'] === [] ? '' : '  ('.implode(', ', $plan['update']).')'));
        $this->line('не чіпати:  '.count($plan['keep']).($plan['keep'] === [] ? '' : '  ('.implode(', ', $plan['keep']).')').($overwrite ? '' : '   — без --overwrite наявний профіль лишається як є'));
        $this->newLine();
        $this->line('Облікові дані НЕ переносяться: '.implode(', ', LegacySupplierPresetRepository::CREDENTIALS).'.');
        $this->line('Їх вводить людина у формі адмінки; доти профіль із входом «form» на вибірку не піде.');

        if (! $apply) {
            $this->newLine();
            $this->warn('Пробний прогін: не записано нічого. Записати — з ключем --apply.');

            return $this->option('verify') ? $this->verify($legacy, $rows) : self::SUCCESS;
        }

        $this->newLine();
        $this->warn('Ця команда ЗАПИШЕ профілі в базу: '.$database);
        if (! $this->option('yes') && ! $this->confirm('Перенести '.(count($plan['create']) + count($plan['update'])).' профілів у цю базу?', false)) {
            $this->line('Нічого не записано.');

            return self::FAILURE;
        }

        $done = SupplierPresetImport::run($rows, apply: true, force: $overwrite);
        $this->info('Записано профілів: '.$done['written'].'  (створено '.count($done['create']).', оновлено '.count($done['update']).')');

        return $this->verify($legacy, $rows);
    }

    /** @param  Collection<int, object>  $rows */
    private function verify(LegacySupplierPresetRepository $legacy, $rows): int
    {
        $this->newLine();
        $this->line('— звірка —');
        $problems = [];

        $there = $legacy->total();
        $here = StockSyncSupplier::count();
        $this->line('кількість:        легасі '.$there.'   тут '.$here.($there === $here ? '' : '   [РОЗБІЖНІСТЬ]'));
        if ($there !== $here) {
            $problems[] = 'кількість профілів не зійшлася';
        }

        foreach ($rows as $row) {
            $code = (string) $row->code;
            $ours = StockSyncSupplier::where('code', $code)->first();
            if ($ours === null) {
                $problems[] = $code.': профілю тут немає';

                continue;
            }
            if (! $legacy->nameMatchesExactly($code, (string) $ours->name)) {
                $problems[] = $code.': назва не збігається побайтово (LIKE BINARY)';
            }
            if ((bool) $ours->is_enabled !== (bool) $row->enabled) {
                $problems[] = $code.': стан «увімкнено» не збігається';
            }
            if (json_decode((string) ($row->column_map ?? 'null'), true) !== $ours->column_map) {
                $problems[] = $code.': розкладка колонок не збігається';
            }
            if ((json_decode((string) ($row->brands ?? '[]'), true) ?: []) !== ($ours->brands ?: [])) {
                $problems[] = $code.': перелік брендів не збігається';
            }
            foreach (LegacySupplierPresetRepository::CREDENTIALS as $column) {
                if (! in_array($ours->getAttribute($column), ['', null, []], true)) {
                    $problems[] = $code.': '.$column.' НЕ порожнє — облікові дані не мали переїжджати';
                }
            }
        }

        $this->line('кирилиця:         назви звірено LIKE BINARY (колація легасі вважає «Ñ» рівним «N»)');
        $this->line('облікові колонки: перевірено на порожнечу в усіх профілях');

        if ($problems !== []) {
            $this->newLine();
            foreach ($problems as $problem) {
                $this->error('  '.$problem);
            }

            return self::FAILURE;
        }

        $this->info('Звірка зійшлася.');

        return self::SUCCESS;
    }
}

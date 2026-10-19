<?php

namespace App\Console\Commands;

use App\Support\Deps\DependencyAudit;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-374: the step that asks whether the borrowed code has declared holes.
 * Exit code 1 when a hole is not covered by a live waiver or composer did not answer;
 * 0 only when the count of active holes is zero. Needs the network, hence not a PHPUnit test.
 */
class DepsAudit extends Command
{
    protected $signature = 'deps:audit';

    protected $description = 'Check composer (and npm, if package.json declares dependencies) for declared security advisories';

    public function handle(): int
    {
        $result = DependencyAudit::run((string) config('dependency-audit.root'), (array) config('dependency-audit.waivers'));

        $file = (string) config('dependency-audit.result_file');
        @file_put_contents($file, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        foreach (['composer' => 'PHP (composer)', 'js' => 'JS (npm)'] as $key => $label) {
            $this->line("{$label}: {$result[$key]['message']}");
            foreach ($result[$key]['lines'] as $line) {
                $this->line("  - {$line}");
            }
        }

        $this->line('league/commonmark у замку: '.($result['commonmark'] ?? 'не знайдено'));

        if (DependencyAudit::failing($result)) {
            $this->error('Залежності: є непрощені діри або перевірка не відповіла.');

            return self::FAILURE;
        }

        $this->info('Залежності: активних дір 0.');

        return self::SUCCESS;
    }
}

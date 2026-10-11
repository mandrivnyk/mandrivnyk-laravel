<?php

namespace App\Modules\Rental\Console\Commands;

use App\Console\Commands\DevGuardedMigrateCommand;
use App\Modules\Rental\Images\OrphanImageFinder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-228-orphan-image-files.md. Finds the image files nobody speaks for; removes them only with
 * `--delete`. Reads the database, writes only to the disk, and never deletes a row.
 *
 * Where it may run is judged by the NAME of the database (P-218), not by APP_ENV. Unlike
 * {@see DevGuardedMigrateCommand::isGuarded()}, which is true for dev because `migrate` is guarded there,
 * dev is allowed here: it is exactly where the litter is. Dev is matched exactly — `mandrivnyk_app_prod`
 * starts with `mandrivnyk_app` and must not pass — and test databases by the shared prefix. There is
 * deliberately no flag that lifts the guard, and it guards the listing as well as the deleting.
 */
class RentalCatalogueImagesPruneOrphansCommand extends Command
{
    protected $signature = 'rental:catalogue:images:prune-orphans
        {--delete : Remove the files found; without it nothing is removed}';

    protected $description = 'Find image files under catalogue/ that no catalogue_images row accounts for; remove them only with --delete';

    public static function mayRunOn(string $database): bool
    {
        return $database === RentalDemoStatesCommand::DEV_DATABASE || str_starts_with($database, DevGuardedMigrateCommand::TEST_PREFIX);
    }

    public function handle(OrphanImageFinder $finder): int
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (! self::mayRunOn($database)) {
            $this->components->error("Відмова: на базі ({$database}) файли зображень не шукаються і не видаляються.");
            $this->line('  Команда працює лише на dev-базі ('.RentalDemoStatesCommand::DEV_DATABASE.') і на тестових ('.DevGuardedMigrateCommand::TEST_PREFIX.'…).');
            $this->line('  Прапорця, що знімає цю перевірку, немає навмисно.');

            return self::FAILURE;
        }

        $found = $finder->find();
        $dirFiles = array_sum(array_map('count', $found['directories']));
        $dirBytes = array_sum(array_map('array_sum', $found['directories']));
        $strayFiles = array_sum(array_map('count', $found['files']));
        $strayBytes = array_sum(array_map('array_sum', $found['files']));

        $this->line('База: '.$database.'. Шукаю в '.OrphanImageFinder::ROOT.'/ (диск public).');
        $this->line('');
        $this->line(sprintf('Вид 1. Каталоги без товару: %d каталогів, %d файлів, %s', count($found['directories']), $dirFiles, $this->size($dirBytes)));
        foreach ($found['directories'] as $dir => $paths) {
            $this->line(sprintf('  %s  %d файлів, %s', $dir, count($paths), $this->size(array_sum($paths))));
        }
        $this->line('');
        $this->line(sprintf('Вид 2. Зайві файли в живих каталогах: %d файлів у %d каталогах, %s', $strayFiles, count($found['files']), $this->size($strayBytes)));
        foreach ($found['files'] as $dir => $paths) {
            $this->line(sprintf('  %s  %d файлів, %s', $dir, count($paths), $this->size(array_sum($paths))));
        }
        $this->line('');
        $this->line(sprintf('Разом: %d файлів, %s.', $dirFiles + $strayFiles, $this->size($dirBytes + $strayBytes)));

        if (! $this->option('delete')) {
            $this->line('Нічого не видалено. Додайте --delete, щоб видалити саме це.');

            return self::SUCCESS;
        }

        $removed = $finder->delete();
        $this->components->info('Видалено файлів: '.count($removed).'. У базі не змінено нічого.');

        return self::SUCCESS;
    }

    private function size(int $bytes): string
    {
        return $bytes.' байт ('.number_format($bytes / 1048576, 2, ',', '').' МБ)';
    }
}

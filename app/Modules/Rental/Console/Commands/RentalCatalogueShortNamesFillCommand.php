<?php

namespace App\Modules\Rental\Console\Commands;

use App\Console\Commands\DevGuardedMigrateCommand;
use Database\Seeders\ProductShortNamesSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-257-short-names-are-filled-by-a-command.md. Applies the seven short names the owner dictated;
 * the values live in {@see ProductShortNamesSeeder} and nowhere else. Without `--apply` it prints the plan and
 * writes nothing. A name already there is never overwritten. Writes only that one column. The column itself is touched only in the seeder (ShortModelNameTest keeps a list of files that may name it).
 *
 * Where it may run is judged by the NAME of the database, exactly as in RentalCatalogueImagesPruneOrphansCommand
 * (P-218/P-228): dev matched exactly, test databases by prefix. There is deliberately no flag that lifts the
 * guard, and it guards the plan as well as the write.
 */
class RentalCatalogueShortNamesFillCommand extends Command
{
    protected $signature = 'rental:catalogue:short-names:fill
        {--apply : Write the names; without it only the plan is printed}';

    protected $description = 'Fill the short names the owner dictated into the empty short-name column of catalogue_products (plan only by default)';

    public static function mayRunOn(string $database): bool
    {
        return $database === RentalDemoStatesCommand::DEV_DATABASE || str_starts_with($database, DevGuardedMigrateCommand::TEST_PREFIX);
    }

    public function handle(): int
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (! self::mayRunOn($database)) {
            $this->components->error("Відмова: на базі ({$database}) короткі назви не пишуться.");
            $this->line('  Команда працює лише на dev-базі ('.RentalDemoStatesCommand::DEV_DATABASE.') і на тестових ('.DevGuardedMigrateCommand::TEST_PREFIX.'…).');
            $this->line('  Прапорця, що знімає цю перевірку, немає навмисно.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $this->line('База: '.$database.'. '.($apply ? 'ЗАПИС' : 'ПЛАН (нічого не пишеться)'));

        $current = ProductShortNamesSeeder::current();
        $counts = ['write' => 0, 'same' => 0, 'kept' => 0, 'missing' => 0];
        foreach (ProductShortNamesSeeder::NAMES as $id => $name) {
            if (! $current->has($id)) {
                $state = 'missing';
                $text = 'товару немає, пропущено';
            } elseif ((string) $current[$id] === '') {
                $state = 'write';
                $text = 'буде записано';
            } elseif ($current[$id] === $name) {
                $state = 'same';
                $text = 'уже збігається';
            } else {
                $state = 'kept';
                $text = 'вже є «'.$current[$id].'», не перезаписується';
            }
            $counts[$state]++;
            $this->line(sprintf('  id %-3d -> %s — %s', $id, $name, $text));
        }
        $this->line(sprintf('Буде записано: %d. Уже збігається: %d. Лишається як є: %d. Товару немає: %d.', $counts['write'], $counts['same'], $counts['kept'], $counts['missing']));

        if (! $apply) {
            $this->line('Нічого не записано. Додайте --apply, щоб записати саме це.');

            return self::SUCCESS;
        }

        $changed = ProductShortNamesSeeder::apply();
        $this->components->info($changed === 0
            ? 'Змінено рядків: 0. Усе вже на місці, нічого не записано.'
            : "Змінено рядків: {$changed}.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Access\DevLogin\DevLoginLinks;
use App\Access\DevLogin\DevLoginPlace;
use App\Models\User;
use App\Modules\Rental\Console\Commands\RentalDemoStatesCommand;
use Illuminate\Console\Command;

/**
 * P-247: prints a one-time, 15-minute link that lets the NAMED, EXISTING user into the admin without a
 * password. It is issued here, in the shell of the dev host, which is the border a stranger does not cross;
 * the route only accepts the token.
 *
 * Takes no password, cookie or token from anyone, creates no user, changes no role. The place is guarded
 * from the first line, before the user is even looked up (P-218), on two grounds, and there is deliberately
 * no flag that lifts the guard.
 */
class DevLoginLinkCommand extends Command
{
    protected $signature = 'dev:login-link {email : the email of an EXISTING user}';

    protected $description = 'Print a one-time 15-minute admin login link for an existing user (dev only; no password)';

    public function handle(DevLoginLinks $links): int
    {
        $database = DevLoginPlace::configuredDatabase();
        $environment = (string) $this->laravel->environment();
        $reasons = DevLoginPlace::refusals($database, $environment);
        if ($reasons !== []) {
            $this->components->error('Відмова: тут посилання входу не видається — '.implode('; ', $reasons).'.');
            $this->line('  Команда працює лише на dev-базі ('.RentalDemoStatesCommand::DEV_DATABASE.') і на тестових ('.DevGuardedMigrateCommand::TEST_PREFIX.'…), і лише в оточенні local.');
            $this->line('  Прапорця, що знімає цю перевірку, немає навмисно.');

            return self::FAILURE;
        }

        $email = (string) $this->argument('email');
        $user = User::where('email', $email)->first();
        if (! $user) {
            $this->components->error("Відмова: користувача з поштою [{$email}] немає. Команда облікових записів не створює — їх заводить власник.");

            return self::FAILURE;
        }

        $token = $links->issue($user);

        $this->line('Користувач: '.$user->email.' (роль: '.($user->role ?? 'немає').')');
        $this->line('Дійсне '.DevLoginLinks::LIFETIME_MINUTES.' хв і лише один перехід. У журналі входу стоятиме саме цей користувач.');
        if ($user->powers() === []) {
            $this->components->warn('У ролі цього користувача немає повноважень: вхід відбудеться, але панель його не пустить.');
        }
        $this->newLine();
        $this->line(url('/dev-login').'?t='.$token);

        return self::SUCCESS;
    }
}

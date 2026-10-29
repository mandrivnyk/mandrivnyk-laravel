<?php

namespace Tests\Feature\Docs;

use App\Modules\Rental\ShopTime;
use App\Support\Docs\DailyReport;
use App\Support\Leftovers\WorkingServerTestDatabases;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * P-565: the daily report says how many test databases lie on the WORKING server. Three sentences, none
 * of which may stand in for another: a number (zero included), «unknown» (the server did not answer - not
 * zero), and «another day» (a photograph of now says nothing about it).
 */
class DailyReportWorkingServerTest extends TestCase
{
    private function line(array $data): string
    {
        return DailyReport::skeleton($data);
    }

    public function test_a_count_above_zero_is_named_with_the_reason_it_is_wrong_and_who_cleans_it(): void
    {
        $text = $this->line(DailyReport::of(ShopTime::dateString(), base_path(), null, null, null, fn (): int => 51));

        $this->assertStringContainsString('тестові бази       — на робочому сервері 51: їх там бути не повинно, мітла їх не дістає', $text);
        $this->assertStringContainsString('прибирає людина', $text);
    }

    public function test_zero_is_a_statement_and_says_so(): void
    {
        $text = $this->line(DailyReport::of(ShopTime::dateString(), base_path(), null, null, null, fn (): int => 0));

        $this->assertStringContainsString('на робочому сервері 0: там їх і не має бути', $text);
    }

    public function test_a_server_that_did_not_answer_is_unknown_and_never_zero(): void
    {
        $text = $this->line(DailyReport::of(ShopTime::dateString(), base_path(), null, null, null, fn (): ?int => null));

        $this->assertStringContainsString('число невідоме', $text);
        $this->assertStringNotContainsString('на робочому сервері 0', $text);
    }

    public function test_another_day_does_not_claim_the_count_of_today(): void
    {
        $asked = false;
        $text = $this->line(DailyReport::of('2019-03-01', base_path(), null, null, null, function () use (&$asked): int {
            $asked = true;

            return 99;
        }));

        $this->assertFalse($asked, 'the server is not even asked for a day that is not today');
        $this->assertStringContainsString('на цей день не міряли', $text);
        $this->assertStringNotContainsString('99', $text);
    }

    public function test_the_command_prints_the_line_from_the_server_it_is_given(): void
    {
        $this->app->instance(WorkingServerTestDatabases::class, new class extends WorkingServerTestDatabases
        {
            public function count(): ?int
            {
                return 7;
            }
        });
        $dir = sys_get_temp_dir().'/p565-'.bin2hex(random_bytes(4));
        mkdir($dir);
        Artisan::call('docs:day', ['--root' => $dir, '--date' => ShopTime::dateString()]);
        exec('rm -rf '.escapeshellarg($dir));

        $this->assertStringContainsString('тестові бази       — на робочому сервері 7', Artisan::output());
    }
}

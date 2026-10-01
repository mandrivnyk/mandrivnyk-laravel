<?php

namespace Tests\Feature\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Etl\LegacyContactSource;
use App\Modules\Customers\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Customers\FakeLegacyContactSource;
use Tests\TestCase;

/** P-55: the commands run, exit by the reconciliation and print aggregates only. */
class ClientsCommandTest extends TestCase
{
    use RefreshDatabase;

    private function bindFixture(): void
    {
        $this->app->instance(LegacyContactSource::class, (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, name: 'Вигадане Ім’я', phone: '0501112233', city: 'Вигадане Місто')
            ->addContact(ClientSource::Shop, 7, name: 'Вигадане Ім’я', phone: '0501112233'));
    }

    public function test_import_with_verify_succeeds_and_prints_no_personal_value(): void
    {
        $this->bindFixture();

        $this->artisan('customers:clients:import', ['--verify' => true])
            ->expectsOutputToContain('Merged across sites: 1')
            ->doesntExpectOutputToContain('Вигадане')
            ->doesntExpectOutputToContain('0501112233')
            ->assertSuccessful();

        $this->assertSame(1, Client::count());
    }

    public function test_verify_fails_on_an_empty_database(): void
    {
        $this->bindFixture();

        $this->artisan('customers:clients:verify')->assertFailed();
    }

    public function test_verify_passes_after_import(): void
    {
        $this->bindFixture();
        $this->artisan('customers:clients:import')->assertSuccessful();

        $this->artisan('customers:clients:verify')->assertSuccessful();
    }
}

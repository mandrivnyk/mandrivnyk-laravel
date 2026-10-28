<?php

namespace Tests\Feature\Customers\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Etl\ClientImporter;
use App\Modules\Customers\Etl\ClientPlanner;
use App\Modules\Customers\Etl\ClientReconciler;
use App\Modules\Customers\Etl\LegacyContactRepository;
use App\Modules\Customers\Etl\LegacyContactSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Customers\FakeLegacyContactSource;
use Tests\TestCase;

/**
 * P-55, "Звірка". Invented data only. Each mismatch below is produced by
 * damaging the app side after a correct import, so the reconciler is shown
 * to fail where it must, not only to pass.
 */
class ClientReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): FakeLegacyContactSource
    {
        return (new FakeLegacyContactSource)
            ->addContact(ClientSource::Prokat, 1, name: 'Ñікіта Перший', phone: '0501112233', city: 'Київ')
            ->addContact(ClientSource::Prokat, 2, name: 'Другий', phone: '0671112233', email: 'Ñ.second@example.test')
            ->addContact(ClientSource::Prokat, 3, name: 'Третій', phone: '12345')
            ->addContact(ClientSource::Shop, 7, name: 'Ñікіта Перший', phone: '+380501112233', city: 'Буча')
            ->addContact(ClientSource::Shop, 8, name: 'Четвертий', phone: '0931112233')
            ->addUnordered(ClientSource::Shop, 5);
    }

    private function imported(): ClientReconciler
    {
        $source = $this->fixture();
        (new ClientImporter($source, new ClientPlanner))->import();

        return new ClientReconciler($source, new ClientPlanner);
    }

    private function mismatches(ClientReconciler $reconciler): array
    {
        return array_values(array_filter($reconciler->run()->lines, fn ($l) => str_starts_with($l, '[MISMATCH]')));
    }

    public function test_a_clean_import_reconciles(): void
    {
        $report = $this->imported()->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $text = implode("\n", $report->lines);
        $this->assertStringContainsString('клієнтів = контакти із замовленням − склеєні (5 − 1)', $text);
        $this->assertStringContainsString('грошових полів немає', $text);
        $this->assertStringContainsString('без перенесеного замовлення (не переносяться) 5', $text);
    }

    public function test_a_report_never_contains_a_fixture_value(): void
    {
        $text = implode("\n", $this->imported()->run()->lines);

        foreach (['Ñікіта', 'Другий', 'Київ', 'Буча', '0501112233', '12345', 'second@example'] as $value) {
            $this->assertStringNotContainsString($value, $text);
        }
    }

    public function test_a_missing_origin_row_fails_the_count_check(): void
    {
        $reconciler = $this->imported();
        ClientLegacyLink::where('source', 'prokat')->where('legacy_contact_id', 2)->delete();

        $lines = implode("\n", $this->mismatches($reconciler));
        $this->assertStringContainsString('prokat: контактів із перенесеним замовленням (COUNT) = рядків походження', $lines);
        $this->assertStringContainsString('prokat: контактів із замовленням без походження', $lines);
    }

    /**
     * P-167: this test used a client WITHOUT a link as "the duplicate". A client without a link is ours
     * (ADR 0029), so that fixture is now the own-row case (below); the duplicate the importer could make
     * is a client that carries a link, and it still turns the count red.
     */
    public function test_a_duplicated_linked_client_fails_the_client_count(): void
    {
        $reconciler = $this->imported();
        $extra = Client::create(['source_site' => 'shop', 'name' => 'Зайвий']);
        ClientLegacyLink::create(['client_id' => $extra->id, 'source' => ClientSource::Shop, 'legacy_contact_id' => 999]);

        $lines = implode("\n", $this->mismatches($reconciler));
        $this->assertStringContainsString('клієнтів = контакти із замовленням − склеєні', $lines);
    }

    /** P-167: a client the owner made by hand (no link) turns nothing red, and the report counts it aloud. */
    public function test_an_own_client_without_a_link_makes_no_check_red(): void
    {
        $reconciler = $this->imported();
        $this->assertTrue($reconciler->run()->ok, 'the premise: green before');

        Client::create(['source_site' => 'prokat', 'name' => 'Власний Ñ', 'phone' => '0990000000', 'phone_key' => '990000000', 'email' => 'own@example.test', 'comment' => 'довгий коментар']);

        $report = $reconciler->run();
        $this->assertSame([], $this->mismatches($reconciler), implode("\n", $report->lines));
        $this->assertTrue($report->ok);
        $this->assertStringContainsString('власних клієнтів (без походження, ADR 0029): 1', implode("\n", $report->lines));
    }

    /**
     * P-167, the other half: with an own client present, divergences in migrated clients are still red.
     * One per family of checks that was narrowed.
     *
     * @return array<string, array{0: \Closure, 1: string}>
     */
    public static function divergences(): array
    {
        $ours = fn () => DB::table('clients')->where('name', 'Другий');

        return [
            'field text' => [fn () => $ours()->update(['name' => 'Другиї']), 'клієнтів: усі поля збігаються побайтово'],
            'text length' => [fn () => $ours()->update(['city' => 'зайве']), 'сума довжин усіх текстових полів'],
            'phone_key' => [fn () => $ours()->update(['phone_key' => '000000000']), 'phone_key = останні дев'],
            'phone_key lost' => [fn () => $ours()->update(['phone_key' => null]), 'клієнтів із phone_key'],
            'source_site' => [fn () => $ours()->update(['source_site' => 'shop']), 'source_site: склеєні й прокатні = prokat'],
            'email lost' => [fn () => $ours()->update(['email' => null]), 'клієнтів із поштою'],
            'email empty string' => [fn () => DB::table('clients')->where('name', 'Третій')->update(['email' => '']), 'клієнтів із порожнім рядком замість пошти'],
            'client lost' => [function () {
                $id = DB::table('clients')->where('name', 'Четвертий')->value('id');
                DB::table('client_legacy_links')->where('client_id', $id)->delete();
                DB::table('clients')->where('id', $id)->delete();
            }, 'клієнтів = контакти із замовленням'],
        ];
    }

    #[DataProvider('divergences')]
    public function test_a_divergence_in_a_migrated_client_is_still_red_with_an_own_client_present(\Closure $break, string $label): void
    {
        $reconciler = $this->imported();
        Client::create(['source_site' => 'prokat', 'name' => 'Власний', 'phone' => '0990000000', 'phone_key' => '990000000', 'email' => 'own@example.test']);
        $this->assertSame([], $this->mismatches($reconciler), 'the premise: green with the own client before the break');

        $break();

        $this->assertTrue(
            collect($this->mismatches($reconciler))->contains(fn (string $l) => str_starts_with($l, "[MISMATCH] {$label}")),
            "expected a red check starting with '{$label}', got: ".implode(' | ', $this->mismatches($reconciler)),
        );
    }

    /** P-167: the narrowed "client without a link" check: a MIGRATED order pointing at a client with no link is red. */
    public function test_a_migrated_order_pointing_at_a_client_without_a_link_is_red(): void
    {
        $reconciler = $this->imported();
        $orphan = Client::create(['source_site' => 'prokat', 'name' => 'Без походження']);
        $this->assertSame([], $this->mismatches($reconciler), 'the premise: an own client alone is not red');

        $this->insertOrder(['customer_id' => $orphan->id, 'legacy_id' => 777]);
        $lines = implode("\n", $this->mismatches($reconciler));
        $this->assertStringContainsString('клієнтів без походження, на яких посилається перенесене замовлення', $lines);

        DB::table('orders')->where('legacy_id', 777)->update(['legacy_id' => null]);
        $this->assertSame([], $this->mismatches($reconciler), 'the same order made by hand (no legacy_id) is ours and not red');
    }

    private function insertOrder(array $attrs): void
    {
        DB::table('orders')->insert($attrs + [
            'site' => 'prokat', 'status' => 'processing', 'channel' => 'phone', 'currency' => 'UAH',
            'total_amount' => 1, 'discount_amount' => 0, 'shipping_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_within_site_merge_is_caught(): void
    {
        $reconciler = $this->imported();
        $one = ClientLegacyLink::where('source', 'prokat')->where('legacy_contact_id', 1)->firstOrFail();
        ClientLegacyLink::where('source', 'prokat')->where('legacy_contact_id', 2)->update(['client_id' => $one->client_id]);

        $lines = implode("\n", $this->mismatches($reconciler));
        $this->assertStringContainsString('склеєних усередині одного сайту', $lines);
    }

    public function test_a_diacritic_flattened_by_the_app_collation_is_caught_by_like_binary(): void
    {
        $reconciler = $this->imported();
        // The app collation treats the two as equal: this is the bug LIKE BINARY exists for.
        DB::table('clients')->where('name', 'Ñікіта Перший')->update(['name' => 'Nікіта Перший']);

        $lines = implode("\n", $this->mismatches($reconciler));
        $this->assertStringContainsString('усі поля збігаються побайтово', $lines);
    }

    public function test_a_wrong_phone_key_is_caught_independently_of_the_planner(): void
    {
        $reconciler = $this->imported();
        DB::table('clients')->where('phone', '0671112233')->update(['phone_key' => '000000000']);

        $lines = implode("\n", $this->mismatches($reconciler));
        $this->assertStringContainsString('phone_key = останні дев', $lines);
    }

    public function test_a_wrong_source_site_is_caught(): void
    {
        $reconciler = $this->imported();
        DB::table('clients')->where('phone', '0931112233')->update(['source_site' => 'prokat']);

        $lines = implode("\n", $this->mismatches($reconciler));
        $this->assertStringContainsString('source_site', $lines);
    }

    public function test_the_expectation_comes_from_legacy_not_from_the_app(): void
    {
        // Legacy gains a contact the app has not seen: the app is unchanged, the report must go red.
        $source = $this->fixture();
        (new ClientImporter($source, new ClientPlanner))->import();
        $source->addContact(ClientSource::Shop, 9, name: 'Новий', phone: '0991112233');

        $report = (new ClientReconciler($source, new ClientPlanner))->run();

        $this->assertFalse($report->ok);
    }

    public function test_the_binding_resolves_to_the_repository_by_default(): void
    {
        $this->assertInstanceOf(
            LegacyContactRepository::class,
            $this->app->make(LegacyContactSource::class),
        );
    }

    /** P-94 */
    public function test_email_reconciles_and_the_report_counts_it(): void
    {
        $text = implode("\n", $this->imported()->run()->lines);

        $this->assertStringContainsString('-- Пошта (P-94', $text);
        $this->assertSame(1, Client::whereNotNull('email')->count());
    }

    public function test_an_email_flattened_by_the_app_collation_is_caught_by_like_binary(): void
    {
        $reconciler = $this->imported();
        DB::table('clients')->where('phone', '0671112233')->update(['email' => 'N.second@example.test']);

        $lines = implode("\n", $this->mismatches($reconciler));
        $this->assertStringContainsString('усі поля збігаються побайтово', $lines);
    }

    public function test_an_empty_string_instead_of_null_email_is_caught(): void
    {
        $reconciler = $this->imported();
        DB::table('clients')->where('phone', '0501112233')->update(['email' => '']);

        $lines = implode("\n", $this->mismatches($reconciler));
        $this->assertStringContainsString('порожнім рядком', $lines);
    }

    public function test_an_email_legacy_gained_after_the_import_turns_the_report_red(): void
    {
        $source = $this->fixture();
        (new ClientImporter($source, new ClientPlanner))->import();
        $source->changeEmail(ClientSource::Prokat, 1, 'late@example.test');

        $lines = implode("\n", $this->mismatches(new ClientReconciler($source, new ClientPlanner)));

        $this->assertStringContainsString('контактів із поштою', $lines);
    }
}

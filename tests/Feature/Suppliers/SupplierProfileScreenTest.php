<?php

namespace Tests\Feature\Suppliers;

use App\Models\User;
use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Suppliers\Etl\LegacySupplierPresetRepository;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\CreateStockSyncSupplier;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\EditStockSyncSupplier;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ListStockSyncSuppliers;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\ColumnMap;
use App\Modules\Suppliers\PriceList\Source\FetchReason;
use App\Modules\Suppliers\PriceList\Source\SavedPriceFile;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * docs/tasks/P-520: the profile form of the legacy plugin, carried over whole.
 *
 * Every password here is plainly fake. Nothing leaves the machine: every fetch runs on `Http::fake()`.
 */
class SupplierProfileScreenTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: as a member of staff with no language of his own sees the panel. The labels are
        // `__()` now, and this test builds the screen WITHOUT a request, so no middleware pins the
        // language and `app.locale` - `en`, the state nobody is ever in - would answer instead. Over
        // HTTP the panel pins it itself (SetAdminLocale), and `AdminLocaleTest` holds that `en` is
        // still what an untouched application says, so the pin stays here and not in `Tests\TestCase`.
        app()->setLocale((string) config('locales.default'));
    }

    private const FAKE = 'not-a-real-password';

    /** The 28 columns of the profile that carry its meaning (everything but id and the two timestamps). */
    private const COLUMNS = [
        'code', 'name', 'is_enabled', 'sort', 'source_type', 'source_path', 'source_url', 'media_url',
        'auth_type', 'auth_login', 'auth_password', 'auth_url', 'auth_extra', 'sheet_index', 'skip_rows',
        'column_map', 'brands', 'variant_rules', 'price_multiplier', 'price_round', 'default_quantity',
        'update_price', 'update_stock', 'zero_missing', 'used_update', 'used_multiplier', 'used_round', 'attribute_map',
    ];

    private function admin(): User
    {
        return User::factory()->fullAccess()->create();
    }

    /** A profile with EVERY block filled, each with a value that is not the column's default. */
    private function fullProfile(string $code = 'full_one'): StockSyncSupplier
    {
        return StockSyncSupplier::create([
            'code' => $code, 'name' => 'Повний профіль', 'is_enabled' => false, 'sort' => 7,
            'source_type' => 'url', 'source_path' => '/srv/prices', 'source_url' => 'https://supplier.invalid/price',
            'media_url' => 'https://supplier.invalid/b2b.xml',
            'auth_type' => 'form', 'auth_login' => 'fake-login', 'auth_password' => self::FAKE, 'auth_url' => 'https://supplier.invalid/login',
            'auth_extra' => ['login_field' => 'user', 'password_field' => 'pw', 'link_pattern' => 'terra-rest',
                'extra_fields' => ['a' => 'b'], 'headers' => ['X-Test' => '1'], 'unknown_key' => 'keep-me'],
            'sheet_index' => 2, 'skip_rows' => 5,
            'column_map' => ['match' => 'vendor_code', 'match_target' => 'sku', 'quantity_mode' => 'flag',
                'price_round_mode' => 'up', 'price_round_step' => 10,
                'barcode' => 6, 'vendor_code' => 0, 'name' => 1, 'brand' => 3, 'color' => 4, 'size' => 11,
                'price' => 2, 'price_opt' => 5, 'quantity' => 8],
            'brands' => ['Tramp', 'Sol'],
            'variant_rules' => ['color_aliases' => ['biege' => 'beige'], 'short_side_mode' => 'always',
                'brand_overrides' => ['Sol' => ['color_aliases' => ['хакі' => 'khaki'], 'short_side_mode' => 'never']]],
            'price_multiplier' => 26.3, 'price_round' => 2, 'default_quantity' => 50,
            'update_price' => false, 'update_stock' => true, 'zero_missing' => false,
            'used_update' => true, 'used_multiplier' => 0.65, 'used_round' => 50,
            'attribute_map' => ['kolr' => 'color', 'rozmir' => 'size'],
        ]);
    }

    /** All 28 columns as the model reads them (enums as strings, the password decrypted), for comparing two states. */
    private function columns(StockSyncSupplier $s): array
    {
        $s = StockSyncSupplier::findOrFail($s->id);
        $out = [];
        foreach (self::COLUMNS as $column) {
            $value = $s->getAttribute($column);
            $out[$column] = $value instanceof \BackedEnum ? $value->value : $value;
        }
        $out['price_multiplier'] = (float) $out['price_multiplier'];
        $out['used_multiplier'] = (float) $out['used_multiplier'];

        return $out;
    }

    private function edit(StockSyncSupplier $s)
    {
        return Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()]);
    }

    public function test_the_column_list_of_this_test_is_the_whole_table(): void
    {
        $table = array_values(array_diff(Schema::getColumnListing('stock_sync_suppliers'), ['id', 'created_at', 'updated_at']));
        $this->assertEqualsCanonicalizing($table, self::COLUMNS, 'a column added to the table must be added to the form AND to this list');
        $this->assertCount(28, self::COLUMNS);
    }

    public function test_saving_a_full_profile_without_touching_it_changes_none_of_its_columns(): void
    {
        $s = $this->fullProfile();
        $before = $this->columns($s);

        $this->edit($s)->call('save')->assertHasNoFormErrors();

        $this->assertEquals($before, $this->columns($s), 'the form is not allowed to lose, add or rewrite anything on its own');
    }

    /**
     * P-661. Three claims about the screen, and the third is the one that matters: the field of phrases
     * shows only in the phrase mode (in the other three it would change nothing), what is typed in it is
     * saved into `column_map` as typed, and a mode saved with NO phrase named comes back as the flag
     * mode - because «everything is nought» would zero a supplier's whole range on the next run.
     */
    public function test_the_phrase_field_shows_only_in_its_mode_and_an_empty_one_falls_back(): void
    {
        $s = $this->fullProfile('phrases');
        $page = $this->edit($s);

        $page->assertFormFieldHidden('column_map.stock_markers');
        $page->fillForm(['column_map.quantity_mode' => 'marker'])->assertFormFieldVisible('column_map.stock_markers');

        $page->fillForm(['column_map.stock_markers' => " В наявності \nЄ на складі"])->call('save')->assertHasNoFormErrors();
        $map = (array) $s->fresh()->column_map;
        $this->assertSame('marker', $map['quantity_mode']);
        $this->assertSame("В наявності\nЄ на складі", $map['stock_markers'], 'saved as typed, bar the edges');

        $this->edit($s)->fillForm(['column_map.stock_markers' => ''])->call('save')->assertHasNoFormErrors();
        $map = (array) $s->fresh()->column_map;
        $this->assertSame('flag', $map['quantity_mode'], 'nothing to compare with is not «nought for everybody»');
        $this->assertArrayNotHasKey('stock_markers', $map, 'and the key goes with the phrases it held');
    }

    public function test_every_block_of_the_form_is_written_and_read_back(): void
    {
        $s = $this->fullProfile();

        $this->edit($s)->fillForm([
            'name' => '  Інша назва ', 'code' => 'Other_Code!', 'is_enabled' => true, 'sort' => '3',
            'source_type' => 'url', 'source_url' => ' https://other.invalid/p ', 'media_url' => 'https://other.invalid/m.xml',
            'auth_type' => 'basic', 'auth_login' => 'other-login', 'new_password' => 'another-fake-password',
            'sheet_index' => '1', 'skip_rows' => '4',
            'column_map' => ['match' => 'barcode', 'match_target' => 'scanbarcode', 'quantity_mode' => 'number',
                'price_round_mode' => 'down', 'price_round_step' => '50',
                'barcode' => 'D', 'vendor_code' => '', 'name' => '1', 'brand' => 'b', 'color' => '', 'size' => '', 'price' => 'C', 'price_opt' => '', 'quantity' => '4'],
            'default_quantity' => '9', 'price_multiplier' => '32,5', 'price_round' => '9',
            'update_stock' => false, 'update_price' => true, 'zero_missing' => true,
            'color_aliases_text' => "Biege = beige\nсалатовий=lime\nbad=1", 'short_side_mode' => 'never',
            'brand_overrides_text' => "Sol | хакі=khaki | always\nTramp | | never",
            'used_update' => false, 'used_multiplier' => '0,5', 'used_round' => '0',
        ])->call('save')->assertHasNoFormErrors();

        $now = $this->columns($s);
        $this->assertSame('other_code', $now['code'], 'the code is lowered and cut to latin letters, digits and underscore, as in the legacy');
        $this->assertSame('Інша назва', $now['name']);
        $this->assertTrue($now['is_enabled']);
        $this->assertSame(3, $now['sort']);
        $this->assertSame('https://other.invalid/p', $now['source_url']);
        $this->assertSame('basic', $now['auth_type']);
        $this->assertSame('another-fake-password', $now['auth_password']);
        $this->assertSame([1, 4, 'C' => null], [$now['sheet_index'], $now['skip_rows'], 'C' => null]);
        $this->assertSame(
            ['barcode' => 3, 'vendor_code' => null, 'name' => 1, 'brand' => 1, 'color' => null, 'size' => null, 'price' => 2, 'price_opt' => null, 'quantity' => 4],
            array_intersect_key($now['column_map'], array_flip(ColumnMap::FIELDS)),
            'a column is typed as a number OR a letter: D and 3 are the same column',
        );
        $this->assertSame(['barcode', 'scanbarcode', 'number', 'down', 50], [
            $now['column_map']['match'], $now['column_map']['match_target'], $now['column_map']['quantity_mode'],
            $now['column_map']['price_round_mode'], $now['column_map']['price_round_step'],
        ]);
        $this->assertSame([9, 32.5, 4], [$now['default_quantity'], $now['price_multiplier'], $now['price_round']], 'the comma is a decimal point; the decimals are cut to 4');
        $this->assertSame([false, true, true], [$now['update_stock'], $now['update_price'], $now['zero_missing']]);
        $this->assertSame(['biege' => 'beige', 'салатовий' => 'lime'], $now['variant_rules']['color_aliases'], 'a synonym whose colour is not a token is dropped');
        $this->assertSame('never', $now['variant_rules']['short_side_mode']);
        $this->assertSame(
            ['Sol' => ['color_aliases' => ['хакі' => 'khaki'], 'short_side_mode' => 'always'], 'Tramp' => ['color_aliases' => [], 'short_side_mode' => 'never']],
            $now['variant_rules']['brand_overrides'],
        );
        $this->assertSame([false, 0.5, 0], [$now['used_update'], $now['used_multiplier'], $now['used_round']]);
        // What the form never shows survives.
        $this->assertSame('keep-me', $now['auth_extra']['unknown_key']);
        $this->assertSame(['a' => 'b'], $now['auth_extra']['extra_fields']);
        $this->assertSame(['X-Test' => '1'], $now['auth_extra']['headers']);

        // And what is stored is what the form shows next time (the password aside: it is never shown).
        $again = $this->edit($s);
        $this->assertSame('D' === 'D' ? '3' : '', (string) $again->get('data.column_map.barcode'));
        $this->assertSame('32.5', $again->get('data.price_multiplier'));
        $this->assertNull($again->get('data.new_password'));
    }

    public function test_the_same_column_as_a_letter_and_as_a_number_is_the_same_column(): void
    {
        $letter = $this->fullProfile('by_letter');
        $number = $this->fullProfile('by_number');

        $this->edit($letter)->fillForm(['column_map' => ['barcode' => 'D'] + $letter->column_map])->call('save');
        $this->edit($number)->fillForm(['column_map' => ['barcode' => '3'] + $number->column_map])->call('save');

        $this->assertSame(3, $letter->fresh()->column_map['barcode']);
        $this->assertSame(3, $number->fresh()->column_map['barcode']);
        $this->assertSame(3, ColumnMap::of($letter->fresh()->column_map)->column('barcode'), 'and the reader that fetches the file reads the same column');
    }

    public function test_a_field_shows_only_where_the_legacy_shows_it(): void
    {
        $s = $this->fullProfile();
        $page = $this->edit($s);

        $page->assertFormFieldIsVisible('source_url')->assertFormFieldIsVisible('auth_type')->assertFormFieldIsVisible('auth_login')
            ->assertFormFieldIsVisible('new_password')->assertFormFieldIsVisible('auth_url')->assertFormFieldIsVisible('auth_extra.login_field')
            ->assertFormFieldIsVisible('auth_extra.link_pattern')->assertFormFieldIsVisible('media_url')->assertFormFieldIsHidden('source_path');

        $page->fillForm(['auth_type' => 'basic'])
            ->assertFormFieldIsVisible('new_password')->assertFormFieldIsHidden('auth_url')->assertFormFieldIsHidden('auth_extra.login_field');
        $page->fillForm(['auth_type' => 'none', 'source_url' => ''])
            ->assertFormFieldIsHidden('new_password')->assertFormFieldIsHidden('auth_login')->assertFormFieldIsHidden('auth_extra.link_pattern');
        $page->fillForm(['source_type' => 'folder'])
            ->assertFormFieldIsVisible('source_path')->assertFormFieldIsHidden('source_url')->assertFormFieldIsHidden('auth_type')->assertFormFieldIsHidden('media_url');
        $page->fillForm(['source_type' => 'upload'])->assertFormFieldIsHidden('source_path');
    }

    /**
     * The twin of {@see self::test_a_field_shows_only_where_the_legacy_shows_it()}, which only looks: a hidden field is
     * not SENT, so a save must leave what is stored behind it alone. `SupplierProfileForm::attributes()` is safe by
     * construction - it starts from the stored profile and overwrites a key only when the answers carry it - and
     * nothing used to hold that. Lose it, and the owner who switches a profile to «папка на сервері» and saves loses
     * the login, the password and the login url, with nothing on screen to say so.
     */
    public function test_a_save_does_not_lose_what_is_stored_behind_a_hidden_field(): void
    {
        $s = $this->fullProfile();
        $raw = fn (): array => (array) DB::table('stock_sync_suppliers')->where('id', $s->id)
            ->first(['auth_login', 'auth_password', 'auth_url', 'source_url', 'media_url']);
        $before = $raw();

        // «Папка на сервері» hides the whole entrance block, exactly as the legacy does.
        $this->edit($s)->fillForm(['source_type' => 'folder', 'source_path' => '/srv/prices'])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame($before, $raw(), 'a hidden field keeps what was stored behind it');
        $this->assertSame('folder', $s->fresh()->source_type->value);
    }

    public function test_the_three_extra_keys_are_ordinary_fields_and_nothing_else_of_it_reaches_the_page(): void
    {
        $s = $this->fullProfile();

        $page = $this->edit($s);
        $this->assertSame('user', $page->get('data.auth_extra.login_field'));
        $this->assertSame('pw', $page->get('data.auth_extra.password_field'));
        $this->assertSame('terra-rest', $page->get('data.auth_extra.link_pattern'));
        $this->assertSame(['login_field', 'password_field', 'link_pattern'], array_keys($page->get('data.auth_extra')), 'the state names three keys and no more');

        $html = $this->actingAs($this->admin())->get(StockSyncSupplierResource::getUrl('edit', ['record' => $s]))->assertOk()->getContent();
        foreach (['keep-me', 'X-Test', self::FAKE] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
        $this->assertStringNotContainsString(substr((string) DB::table('stock_sync_suppliers')->where('id', $s->id)->value('auth_password'), 0, 40), $html);
    }

    public function test_a_new_profile_starts_as_the_legacys_blank_and_is_saved_through_the_same_rules(): void
    {
        $page = Livewire::actingAs($this->admin())->test(CreateStockSyncSupplier::class);
        $this->assertEquals(
            ['upload', 'none', true, false, false, false, false, '0.7', 100, '1'],
            [$page->get('data.source_type'), $page->get('data.auth_type'), $page->get('data.is_enabled'), $page->get('data.update_stock'),
                $page->get('data.update_price'), $page->get('data.zero_missing'), $page->get('data.used_update'),
                $page->get('data.used_multiplier'), $page->get('data.used_round'), $page->get('data.price_multiplier')],
            'the blank profile of the legacy: enabled, upload, no entrance, the four switches OFF',
        );

        $page->fillForm(['code' => 'New Supplier', 'name' => ''])->call('create')->assertHasNoFormErrors();

        $made = StockSyncSupplier::where('code', 'newsupplier')->firstOrFail();
        $this->assertSame('newsupplier', $made->name, 'an empty name is the code, as in the legacy');
        $this->assertFalse($made->update_stock);
        $this->assertSame('login', $made->auth_extra['login_field']);
    }

    public function test_the_code_is_required_and_unique_with_the_legacys_own_words(): void
    {
        $this->fullProfile('taken');
        $page = Livewire::actingAs($this->admin())->test(CreateStockSyncSupplier::class);

        $page->fillForm(['code' => '!!!'])->call('create')->assertHasFormErrors(['code']);
        $page->fillForm(['code' => 'Taken'])->call('create')->assertHasFormErrors(['code']);
        $this->assertSame(1, StockSyncSupplier::count());

        $other = $this->fullProfile('second');
        $this->edit($other)->fillForm(['code' => 'taken'])->call('save')->assertHasFormErrors(['code']);
        $this->assertSame('second', $other->fresh()->code);
        $this->edit($other)->fillForm(['code' => 'second'])->call('save')->assertHasNoFormErrors();
    }

    public function test_a_profile_is_deleted_with_its_journal_and_its_kept_file_after_a_confirmation(): void
    {
        Storage::fake('local');
        $s = $this->fullProfile();
        $keep = $this->fullProfile('keep_me');
        StockSyncRun::create(['stock_sync_supplier_id' => $s->id, 'mode' => 'preview', 'status' => 'done', 'started_at' => now()]);
        $file = sys_get_temp_dir().'/'.uniqid('p520_').'.xlsx';
        file_put_contents($file, 'x');
        SavedPriceFile::put($s, $file, 'price.xlsx');
        $this->assertNotNull(SavedPriceFile::get($s));

        $delete = TestAction::make('deleteProfile')->schemaComponent('form-actions', schema: 'content');
        $page = $this->edit($s)->mountAction($delete)->assertActionMounted($delete);
        $this->assertNotNull(StockSyncSupplier::find($s->id), 'the confirmation alone deletes nothing');
        $page->callMountedAction();

        $this->assertNull(StockSyncSupplier::find($s->id));
        $this->assertSame(0, DB::table('stock_sync_runs')->where('stock_sync_supplier_id', $s->id)->count(), 'its runs go with it');
        $this->assertNull(SavedPriceFile::get($s), 'and the file kept for it');
        $this->assertNotNull(StockSyncSupplier::find($keep->id), 'another profile is not touched');
        unlink($file);
    }

    public function test_the_catalogue_brands_fill_the_right_hand_list_and_the_arrows_move_them(): void
    {
        foreach (['Tramp (Україна)', 'Sol', 'Osprey'] as $name) {
            $this->brandOf($this->product('p-'.md5($name)), $name);
        }
        $s = StockSyncSupplier::create(['code' => 'tramp', 'name' => 'Tramp', 'brands' => ['tramp', 'Unknown']]);

        $page = $this->edit($s);
        $this->assertSame(['Tramp (Україна)', 'Unknown'], $page->get('data.brands'), 'a stored brand is brought to the catalogue spelling; one the catalogue lacks stays');

        $page->fillForm(['brands_picked_available' => ['Osprey', 'Sol']])->callFormComponentAction('brandMover', 'brandAdd');
        $this->assertSame(['Tramp (Україна)', 'Unknown', 'Osprey', 'Sol'], $page->get('data.brands'));
        $page->fillForm(['brands_picked_added' => ['Unknown', 'Sol']])->callFormComponentAction('brandMover', 'brandRemove');
        $this->assertSame(['Tramp (Україна)', 'Osprey'], $page->get('data.brands'));

        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame(['Tramp (Україна)', 'Osprey'], $s->fresh()->brands, '"Зберегти" writes the catalogue form');
    }

    private function brandOf(CatalogueProduct $product, string $brand): void
    {
        $attribute = CatalogueAttribute::firstOrCreate(
            ['code' => 'brand'],
            ['value_type' => AttributeValueType::Varchar, 'is_selectable' => true, 'is_multiple' => false, 'status' => AttributeStatus::Public, 'sort' => 0],
        );
        $option = CatalogueAttributeValueOption::firstOrCreate(['catalogue_attribute_id' => $attribute->id, 'value' => $brand], ['sort' => 0]);
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id,
            'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id,
            'sort' => 0,
        ]);
    }

    private function xlsxResponse(): string
    {
        $path = sys_get_temp_dir().'/'.uniqid('p520_').'.xlsx';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="TDSheet" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><v>4743131038288</v></c></row></sheetData></worksheet>');
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    public function test_the_probe_saves_the_profile_first_then_reads_the_file_and_says_the_sheets(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response($this->xlsxResponse(), 200)]);
        $s = StockSyncSupplier::create(['code' => 'open_one', 'name' => 'Open', 'source_type' => 'url', 'source_url' => 'https://supplier.invalid/old.xlsx', 'auth_type' => 'none']);

        $page = $this->edit($s)->fillForm(['source_url' => 'https://supplier.invalid/new.xlsx'])->call('probeSource');

        $this->assertSame('https://supplier.invalid/new.xlsx', $s->fresh()->source_url, 'the profile is saved BEFORE the probe, so the probe reads what is on the screen');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'new.xlsx'));
        $result = $page->get('probeResult');
        $this->assertTrue($result['ok']);
        $this->assertSame(['TDSheet'], $result['sheets']);
        // P-530: and it says it OUT LOUD, with the same sentence the line beside the button says. Asserted BEFORE
        // the plain `get()` below: that request pulls the session, and the notification would be gone with it.
        $page->assertNotified('Файл прочитано. '.$result['name'].' · аркуші: TDSheet');
        $html = $this->actingAs($this->admin())->get(StockSyncSupplierResource::getUrl('edit', ['record' => $s]))->getContent();
        $page->assertSee('Файл прочитано.')->assertSee('аркуші: TDSheet');
        $this->assertStringContainsString('Перевірити джерело', $html, 'and the button is on the real page');
    }

    public function test_the_probe_names_the_reason_it_failed_and_carries_no_secret(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response('<html>вхід</html>', 200)]);
        $s = $this->fullProfile('refused');

        $page = $this->edit($s)->call('probeSource');
        $result = $page->get('probeResult');
        $this->assertFalse($result['ok']);
        $this->assertSame(FetchReason::LoginRefused->value, $result['reason']);
        $page->assertSee(FetchReason::LoginRefused->sentence());
        $page->assertNotified(FetchReason::LoginRefused->sentence());
        $this->assertStringNotContainsString(self::FAKE, json_encode($page->get('probeResult')));
        $this->assertStringNotContainsString(self::FAKE, $page->html());

        // A profile whose entrance has not been typed in refuses by NAME, and sends nothing to the supplier.
        Http::fake();
        $bare = StockSyncSupplier::create(['code' => 'bare', 'name' => 'Bare', 'source_type' => 'url', 'source_url' => 'https://supplier.invalid/p', 'auth_type' => 'form']);
        $result = $this->edit($bare)->call('probeSource')->get('probeResult');
        $this->assertSame(FetchReason::NoCredentials->value, $result['reason']);
        Http::assertNothingSent();
    }

    /**
     * P-530: the card asks for this one by BREAKAGE, and the shape of the assertion is what makes it work. The title
     * is compared EXACTLY with the reason's own sentence, so anything appended to it - a url with the entrance in
     * it, the login, the password - makes this red. (Measured: append $record->auth_login to probeSentence() and
     * this test falls, while a `assertStringNotContainsString` on the page alone would not.)
     */
    public function test_what_the_notification_says_about_a_refusal_carries_no_credential(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response('<html>вхід</html>', 200)]);
        $s = $this->fullProfile('loud_refusal');
        $this->assertSame('fake-login', $s->auth_login, 'the fixture really holds all four, or the search proves nothing');
        $this->assertSame('https://supplier.invalid/login', $s->auth_url);

        $page = $this->edit($s)->call('probeSource');

        $page->assertNotified(FetchReason::LoginRefused->sentence());
        foreach ([self::FAKE, 'fake-login', 'https://supplier.invalid/login', 'user', 'pw', 'terra-rest'] as $secret) {
            $this->assertStringNotContainsString($secret, StockSyncSupplierResource::probeSentence($page->get('probeResult')), $secret);
        }
    }

    public function test_the_probe_on_the_create_page_creates_the_profile_and_the_answer_follows_to_its_page(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response($this->xlsxResponse(), 200)]);

        Livewire::actingAs($this->admin())->test(CreateStockSyncSupplier::class)
            ->fillForm(['code' => 'brand_new', 'source_type' => 'url', 'source_url' => 'https://supplier.invalid/p.xlsx'])
            ->call('probeSource');

        $made = StockSyncSupplier::where('code', 'brand_new')->firstOrFail();
        $this->assertTrue(session('supplier-probe-result')['ok']);
        Notification::assertNotified(); // P-530: the second button answers out loud as well
        $this->edit($made)->assertSee('Файл прочитано.');
    }

    public function test_the_starting_profiles_are_added_and_only_the_missing_ones(): void
    {
        $rows = collect([
            (object) ['code' => 'tramp', 'name' => 'Tramp', 'enabled' => 1, 'sort' => 30, 'source_type' => 'url', 'source_path' => '', 'source_url' => '', 'media_url' => '',
                'auth_type' => 'form', 'sheet_index' => 0, 'skip_rows' => 0, 'column_map' => '{"name":1}', 'brands' => '["Tramp"]',
                'price_multiplier' => 1, 'price_round' => 0, 'default_quantity' => 0, 'update_price' => 1, 'update_stock' => 1, 'zero_missing' => 1,
                'used_update' => 1, 'used_multiplier' => 0.7, 'used_round' => 100],
            (object) ['code' => 'elan', 'name' => 'Elan', 'enabled' => 1, 'sort' => 50, 'source_type' => 'upload', 'source_path' => '', 'source_url' => '', 'media_url' => '',
                'auth_type' => 'none', 'sheet_index' => 0, 'skip_rows' => 0, 'column_map' => '{}', 'brands' => '[]',
                'price_multiplier' => 32, 'price_round' => 0, 'default_quantity' => 0, 'update_price' => 0, 'update_stock' => 0, 'zero_missing' => 0,
                'used_update' => 0, 'used_multiplier' => 0.7, 'used_round' => 100],
        ]);
        $this->app->instance(LegacySupplierPresetRepository::class, new class($rows) extends LegacySupplierPresetRepository
        {
            public function __construct(private $rows) {}

            public function presets(): Collection
            {
                return $this->rows;
            }
        });
        $mine = StockSyncSupplier::create(['code' => 'tramp', 'name' => 'My own name for it']);

        Livewire::actingAs($this->admin())->test(ListStockSyncSuppliers::class)
            ->callAction('installPresets')->assertNotified('Додано стартових профілів: 1')
            ->callAction('installPresets')->assertNotified('Усі стартові профілі вже є.');

        $this->assertSame('My own name for it', $mine->fresh()->name, 'a profile that is there is not touched');
        $this->assertSame(1, StockSyncSupplier::where('code', 'elan')->count());
    }

    public function test_the_screen_opens_over_http_in_all_three_places(): void
    {
        $s = $this->fullProfile();
        $this->actingAs($this->admin());

        $this->get(StockSyncSupplierResource::getUrl('index'))->assertOk()->assertSee('Новий постачальник')->assertSee('Додати стартові профілі');
        $this->get(StockSyncSupplierResource::getUrl('create'))->assertOk()->assertSee('Правила назв варіантів')->assertSee('Глобальний словник кольорів');
        $this->get(StockSyncSupplierResource::getUrl('edit', ['record' => $s]))->assertOk()->assertSee('Зберегти профіль')->assertSee('Перевірити джерело')->assertSee('Видалити');
    }

    public function test_the_global_colour_dictionary_is_a_modal_with_the_legacys_words(): void
    {
        $s = $this->fullProfile();

        $dictionary = TestAction::make('globalColorDictionary')->schemaComponent('colorDictionary');
        $this->edit($s)->assertSee('Глобальний словник кольорів')->mountAction($dictionary)->assertActionMounted($dictionary)
            ->assertMountedActionModalSee(['Глобальний словник кольорів', 'діє для всіх постачальників завжди', 'чорний', 'Лише для спальників']);
    }

    public function test_a_user_without_the_power_does_not_get_in(): void
    {
        $s = $this->fullProfile();
        $this->actingAs(User::factory()->create());

        $this->get(StockSyncSupplierResource::getUrl('edit', ['record' => $s]))->assertForbidden();
    }
}

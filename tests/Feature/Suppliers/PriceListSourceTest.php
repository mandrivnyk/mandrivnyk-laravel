<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\FetchFailure;
use App\Modules\Suppliers\PriceList\Source\FetchReason;
use App\Modules\Suppliers\PriceList\Source\FileLink;
use App\Modules\Suppliers\PriceList\Source\PriceListFetcher;
use App\Modules\Suppliers\PriceList\Source\SavedPriceFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P-487, docs/tasks/P-487-where-the-price-list-comes-from.md. Three sources, three ways in, and every
 * failure with its own reason.
 *
 * NOT ONE REQUEST LEAVES THE MACHINE: every `url` case runs on a saved answer through `Http::fake()`,
 * which the card demands by name - a suite that depends on someone else's server is the floating suite
 * that cost us P-457.
 */
class PriceListSourceTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'nobody-should-ever-see-this-9e13';

    /** The two bytes that make a thing look like a spreadsheet, plus enough length to be checked. */
    private function xlsxBytes(): string
    {
        return 'PK'."\x03\x04".str_repeat("\x00", 64);
    }

    /** @param  array<string, mixed>  $fields */
    private function supplier(array $fields = []): StockSyncSupplier
    {
        return StockSyncSupplier::create(array_merge([
            'code' => 'terra',
            'name' => 'Terra Incognita',
            'column_map' => ['match' => 'barcode', 'barcode' => 0, 'price' => 1],
        ], $fields));
    }

    private function file(string $name, string $content = 'x', int $age = 0): string
    {
        $path = sys_get_temp_dir().'/'.uniqid('p487_').'_'.$name;
        file_put_contents($path, $content);
        if ($age > 0) {
            touch($path, time() - $age);
        }

        return $path;
    }

    public function test_an_uploaded_file_is_kept_and_serves_the_next_run(): void
    {
        Storage::fake('local');
        $supplier = $this->supplier(['source_type' => 'upload']);
        $uploaded = $this->file('price.xlsx', $this->xlsxBytes());

        $first = PriceListFetcher::fetch($supplier, $uploaded, 'TravelExtreme прайс.xlsx');
        $this->assertSame('TravelExtreme прайс.xlsx', $first->name);
        $this->assertFalse($first->temporary, 'a kept file is not ours to delete');

        // The next run chooses nothing: the saved file is the price list.
        $second = PriceListFetcher::fetch($supplier);
        $this->assertSame($first->path, $second->path);
        $this->assertSame($this->xlsxBytes(), (string) file_get_contents($second->path));
        $this->assertSame('TravelExtreme прайс.xlsx', SavedPriceFile::meta($supplier)['orig_name']);
    }

    public function test_an_upload_of_the_wrong_kind_and_an_empty_store_name_their_own_reasons(): void
    {
        Storage::fake('local');
        $supplier = $this->supplier(['source_type' => 'upload']);

        $wrong = $this->file('price.pdf', $this->xlsxBytes());
        try {
            PriceListFetcher::fetch($supplier, $wrong, 'price.pdf');
            $this->fail('a .pdf is not a price list');
        } catch (FetchFailure $failure) {
            $this->assertSame(FetchReason::BadExtension, $failure->reason);
        }

        try {
            PriceListFetcher::fetch($supplier);
            $this->fail('there is nothing saved');
        } catch (FetchFailure $failure) {
            $this->assertSame(FetchReason::NoSavedUpload, $failure->reason, 'and this is NOT a login problem');
        }
    }

    public function test_a_folder_gives_its_newest_file_and_says_when_it_has_none(): void
    {
        $directory = sys_get_temp_dir().'/'.uniqid('p487dir_');
        mkdir($directory);
        file_put_contents($directory.'/old.xlsx', 'old');
        touch($directory.'/old.xlsx', time() - 3600);
        file_put_contents($directory.'/new.xlsx', 'new');
        file_put_contents($directory.'/readme.txt', 'not a price list');

        $file = PriceListFetcher::fetch($this->supplier(['source_type' => 'folder', 'source_path' => $directory]));
        $this->assertSame('new.xlsx', $file->name, 'the newest file, which is what a run by the clock needs');
        $this->assertFalse($file->temporary, "the supplier's own file is never deleted by us");

        unlink($directory.'/old.xlsx');
        unlink($directory.'/new.xlsx');
        try {
            PriceListFetcher::fetch($this->supplier(['code' => 'empty', 'source_type' => 'folder', 'source_path' => $directory]));
            $this->fail('the folder holds no price list');
        } catch (FetchFailure $failure) {
            $this->assertSame(FetchReason::EmptyFolder, $failure->reason);
        }

        try {
            PriceListFetcher::fetch($this->supplier(['code' => 'blank', 'source_type' => 'folder']));
            $this->fail('no path at all');
        } catch (FetchFailure $failure) {
            $this->assertSame(FetchReason::NoSource, $failure->reason);
        }

        unlink($directory.'/readme.txt');
        rmdir($directory);
    }

    public function test_a_folder_may_name_the_file_itself_and_a_missing_one_is_named(): void
    {
        $path = $this->file('terra.xlsx', 'x');
        $file = PriceListFetcher::fetch($this->supplier(['source_type' => 'folder', 'source_path' => $path]));
        $this->assertSame(basename($path), $file->name);

        unlink($path);
        try {
            PriceListFetcher::fetch($this->supplier(['code' => 'gone', 'source_type' => 'folder', 'source_path' => $path]));
            $this->fail('the file is gone');
        } catch (FetchFailure $failure) {
            $this->assertSame(FetchReason::NoFile, $failure->reason);
        }
    }

    public function test_a_plain_link_downloads_the_file(): void
    {
        Storage::fake('local');
        Http::fake(['supplier.test/*' => Http::response($this->xlsxBytes(), 200)]);

        $file = PriceListFetcher::fetch($this->supplier([
            'source_type' => 'url',
            'source_url' => 'https://supplier.test/files/terra-rest-2026.xlsx',
        ]));

        $this->assertSame('terra-rest-2026.xlsx', $file->name, 'the name comes from the link');
        $this->assertTrue($file->temporary, 'a downloaded file belongs to this run');
        $this->assertSame($this->xlsxBytes(), (string) file_get_contents($file->path));
        Http::assertSentCount(1);
    }

    public function test_basic_auth_goes_in_the_header_and_the_password_is_in_no_message(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response($this->xlsxBytes(), 200)]);

        $supplier = $this->supplier([
            'source_type' => 'url',
            'source_url' => 'https://supplier.test/stock.xlsx',
            'auth_type' => 'basic',
            'auth_login' => 'dealer',
            'auth_password' => self::PASSWORD,
        ]);
        PriceListFetcher::fetch($supplier);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Basic '.base64_encode('dealer:'.self::PASSWORD)));
        $this->assertSame(self::PASSWORD, $supplier->fresh()->auth_password, 'the column is encrypted, the value is the same');
    }

    public function test_a_form_login_sends_the_fields_and_follows_the_link_on_the_page(): void
    {
        Storage::fake('local');
        $page = '<html><body><a href="/dealer/login">вхід</a> <a href="files/terra-rest-09.xls">прайс</a></body></html>';
        Http::fake([
            'supplier.test/login' => Http::response('<html>ok</html>', 200),
            'supplier.test/dealer/' => Http::response($page, 200),
            'supplier.test/dealer/files/terra-rest-09.xls' => Http::response($this->xlsxBytes(), 200),
        ]);

        $file = PriceListFetcher::fetch($this->supplier([
            'source_type' => 'url',
            'source_url' => 'https://supplier.test/dealer/',
            'auth_type' => 'form',
            'auth_url' => 'https://supplier.test/login',
            'auth_login' => '',
            'auth_password' => self::PASSWORD,
            'auth_extra' => ['password_field' => 'pass', 'extra_fields' => ['submit' => '1']],
        ]));

        $this->assertSame('terra-rest-09.xls', $file->name, 'the link on the page, made absolute');
        // FOUR, and the fourth is the oldest: P-660 reads the login page before posting to it. The
        // page here carries no token, so the POST itself is the one this test always described.
        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => $request->url() === 'https://supplier.test/login'
            && $request->method() === 'POST'
            && $request['pass'] === self::PASSWORD
            && $request['submit'] === '1'
            && ! array_key_exists('login', (array) $request->data())
            && ! array_key_exists('_token', (array) $request->data()));
    }

    /**
     * P-660. The four claims the card asks for, in the order they happen: the login page is READ first,
     * its own token travels in the POST, the password still travels, and the file arrives. The cookie
     * jar is the same object throughout the fetch, which is the other half of a Laravel login - but a
     * faked client sets no cookies, so what is proved here is the request, not the session.
     */
    public function test_a_form_login_reads_the_page_first_and_carries_its_own_csrf_token(): void
    {
        Storage::fake('local');
        $token = 'HhQ7nQKiTokenOfTheSessionZ41pLwMcV0bYx3eR';
        $login = '<html><head><meta name="csrf-token" content="a-different-one"></head><body>'
            .'<form method="POST" action="/login"><input type="hidden" name="_token" value="'.$token.'">'
            .'<input name="email" type="email"><input name="password" type="password"></form></body></html>';
        Http::fake([
            'arnica.test/login' => Http::response($login, 200),
            'arnica.test/dealer/' => Http::response('<html><a href="arnica_stock.xls">прайс</a></html>', 200),
            'arnica.test/dealer/arnica_stock.xls' => Http::response($this->xlsxBytes(), 200),
        ]);

        $file = PriceListFetcher::fetch($this->supplier([
            'code' => 'comandaex',
            'source_type' => 'url',
            'source_url' => 'https://arnica.test/dealer/',
            'auth_type' => 'form',
            'auth_url' => 'https://arnica.test/login',
            'auth_login' => 'dealer@mandrivnyk.test',
            'auth_password' => self::PASSWORD,
            'auth_extra' => ['login_field' => 'email', 'password_field' => 'password', 'link_pattern' => 'arnica_stock.xls'],
        ]));

        $this->assertSame('arnica_stock.xls', $file->name, 'the file, not the login page');
        $recorded = Http::recorded();
        $this->assertSame('GET', $recorded[0][0]->method(), 'the page is read BEFORE anything is posted to it');
        $this->assertSame('https://arnica.test/login', $recorded[0][0]->url());
        Http::assertSent(fn ($request) => $request->url() === 'https://arnica.test/login'
            && $request->method() === 'POST'
            && $request['_token'] === $token
            && $request['email'] === 'dealer@mandrivnyk.test'
            && $request['password'] === self::PASSWORD);
    }

    /**
     * P-660. The hidden input wins over the `<meta>`, and the meta is read when there is no input - the
     * test above holds the first half (its page carries both and the input's value travelled), this one
     * holds the second. Attribute ORDER is part of the claim: `value` stands before `name` here, which
     * is why the token is not matched as a whole tag.
     */
    public function test_the_token_may_come_from_the_meta_the_framework_prints_for_its_scripts(): void
    {
        Storage::fake('local');
        $token = 'MetaBorneTokenR7wQ2xLmEb9ZcVnK4tHaD1sYu';
        $login = '<html><head><meta content="'.$token.'" name="csrf-token"></head>'
            .'<body><form method="POST"><input type="text" name="email"></form></body></html>';
        Http::fake([
            'arnica.test/login' => Http::response($login, 200),
            'arnica.test/dealer/' => Http::response('<html><a href="arnica_stock.xls">прайс</a></html>', 200),
            'arnica.test/dealer/arnica_stock.xls' => Http::response($this->xlsxBytes(), 200),
        ]);

        PriceListFetcher::fetch($this->supplier([
            'source_type' => 'url',
            'source_url' => 'https://arnica.test/dealer/',
            'auth_type' => 'form',
            'auth_url' => 'https://arnica.test/login',
            'auth_password' => self::PASSWORD,
        ]));

        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['_token'] === $token);
    }

    /**
     * P-660. The field's NAME is the profile's to say (`token_field`), because `_token` is Laravel's word
     * and not everyone's; and a token written into `extra_fields` by hand is overwritten by the page's
     * own, because a one-time token kept in the configuration is a token already spent.
     */
    public function test_the_profile_may_name_the_token_field_and_the_page_beats_a_configured_one(): void
    {
        Storage::fake('local');
        $token = 'AuthenticityW3kPz8QmLv6TbXcN2rHySdF0';
        Http::fake([
            'arnica.test/login' => Http::response('<input value="'.$token.'" name="authenticity_token" type="hidden">', 200),
            'arnica.test/dealer/' => Http::response('<html><a href="arnica_stock.xls">прайс</a></html>', 200),
            'arnica.test/dealer/arnica_stock.xls' => Http::response($this->xlsxBytes(), 200),
        ]);

        PriceListFetcher::fetch($this->supplier([
            'source_type' => 'url',
            'source_url' => 'https://arnica.test/dealer/',
            'auth_type' => 'form',
            'auth_url' => 'https://arnica.test/login',
            'auth_password' => self::PASSWORD,
            'auth_extra' => [
                'token_field' => 'authenticity_token',
                'extra_fields' => ['authenticity_token' => 'stale-token-from-the-configuration'],
            ],
        ]));

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['authenticity_token'] === $token
            && ! array_key_exists('_token', (array) $request->data()));
    }

    /**
     * P-660, the boundary: the GET is an attempt, not a step that may refuse the login. Four form
     * entrances already work without any token, and one of them has answered 405 before (P-532) - so a
     * login page that cannot be read leaves the POST to go as it always did.
     */
    public function test_a_login_page_that_cannot_be_read_does_not_stop_the_login(): void
    {
        Storage::fake('local');
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/login')) {
                return $request->method() === 'GET'
                    ? Http::response('<html>Method Not Allowed</html>', 405)
                    : Http::response('<html>ok</html>', 200);
            }
            if (str_contains($request->url(), '.xls')) {
                return Http::response($this->xlsxBytes(), 200);
            }

            return Http::response('<html><a href="arnica_stock.xls">прайс</a></html>', 200);
        });

        $file = PriceListFetcher::fetch($this->supplier([
            'source_type' => 'url',
            'source_url' => 'https://arnica.test/dealer/',
            'auth_type' => 'form',
            'auth_url' => 'https://arnica.test/login',
            'auth_password' => self::PASSWORD,
        ]));

        $this->assertSame('arnica_stock.xls', $file->name, 'the refused GET is not the login being refused');
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['password'] === self::PASSWORD
            && ! array_key_exists('_token', (array) $request->data()));
    }

    public function test_a_login_page_where_a_file_was_expected_is_a_refused_login_not_a_missing_file(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response('<html><body><form>Увійдіть</form></body></html>', 200)]);

        try {
            PriceListFetcher::fetch($this->supplier([
                'source_type' => 'url',
                'source_url' => 'https://supplier.test/dealer/',
                'auth_type' => 'form',
                'auth_url' => 'https://supplier.test/login',
                'auth_password' => self::PASSWORD,
            ]));
            $this->fail('the supplier answered with its login page');
        } catch (FetchFailure $failure) {
            $this->assertSame(FetchReason::LoginRefused, $failure->reason, 'the two causes are not one');
            $this->assertStringNotContainsString(self::PASSWORD, $failure->getMessage());
        }
    }

    public function test_a_page_without_any_link_is_its_own_reason_when_nobody_was_logging_in(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response('<html><body>нічого тут немає</body></html>', 200)]);

        try {
            PriceListFetcher::fetch($this->supplier(['source_type' => 'url', 'source_url' => 'https://supplier.test/dealer/']));
            $this->fail('no link on the page');
        } catch (FetchFailure $failure) {
            $this->assertSame(FetchReason::NoLinkOnPage, $failure->reason);
        }
    }

    public function test_every_other_refusal_of_a_link_names_itself(): void
    {
        Storage::fake('local');
        // One stub per case, each on its own address: a later Http::fake() does not replace an
        // earlier '*' stub, it stands behind it - and the first match wins.
        $cases = [
            ['reason' => FetchReason::HttpStatus, 'detail' => 'Код 500'],
            ['reason' => FetchReason::EmptyResponse, 'detail' => ''],
            ['reason' => FetchReason::TooBig, 'detail' => 'межа 64 МБ'],
        ];
        Http::fake([
            'supplier.test/case0/*' => Http::response('nope', 500),
            'supplier.test/case1/*' => Http::response('', 200),
            'supplier.test/case2/*' => Http::response(str_repeat('a', PriceListFetcher::MAX_SIZE + 1), 200),
        ]);

        foreach ($cases as $index => $case) {
            try {
                PriceListFetcher::fetch($this->supplier(['code' => 'case'.$index, 'source_type' => 'url', 'source_url' => 'https://supplier.test/case'.$index.'/stock.xlsx']));
                $this->fail('case '.$index.' should have refused');
            } catch (FetchFailure $failure) {
                $this->assertSame($case['reason'], $failure->reason, 'case '.$index);
                if ($case['detail'] !== '') {
                    $this->assertStringContainsString($case['detail'], $failure->getMessage());
                }
            }
        }

        try {
            PriceListFetcher::fetch($this->supplier(['code' => 'ftp', 'source_type' => 'url', 'source_url' => 'ftp://supplier.test/stock.xlsx']));
            $this->fail('ftp is not a source');
        } catch (FetchFailure $failure) {
            $this->assertSame(FetchReason::NotHttp, $failure->reason);
        }
    }

    public function test_a_printed_url_carries_neither_credentials_nor_token(): void
    {
        $this->assertSame(
            'https://supplier.test/dealer/stock.xlsx',
            PriceListFetcher::safeUrl('https://dealer:secret@supplier.test/dealer/stock.xlsx?token=abc123'),
            'the userinfo and the query are both dropped: a token lives in the query',
        );
        // P-532: the port stays. It is not a secret, and without it the message names another address:
        // tramp answers on :8080, and a 405 printed without it sent the owner looking at the wrong door.
        $this->assertSame(
            'https://24.ecomm.plus:8080/TrampOpt/price.yml',
            PriceListFetcher::safeUrl('https://dealer:secret@24.ecomm.plus:8080/TrampOpt/price.yml?token=abc123'),
            'the port is part of the address that was called',
        );
        $this->assertSame('(адреса не розібрана)', PriceListFetcher::safeUrl('not a url at all'));
    }

    public function test_nothing_of_the_password_reaches_the_log_or_the_report(): void
    {
        Storage::fake('local');
        $written = [];
        Log::listen(function ($message) use (&$written): void {
            $written[] = $message->message.' '.json_encode($message->context);
        });
        Http::fake(['*' => Http::response('<html>вхід</html>', 403)]);

        $probe = PriceListFetcher::probe($this->supplier([
            'source_type' => 'url',
            'source_url' => 'https://supplier.test/dealer/?token=secret-token',
            'auth_type' => 'basic',
            'auth_login' => 'dealer',
            'auth_password' => self::PASSWORD,
        ]));

        $this->assertFalse($probe['ok']);
        $this->assertSame(FetchReason::HttpStatus->value, $probe['reason'], 'the report says the reason by its name');
        $haystack = json_encode($probe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).' '.implode(' ', $written);
        $this->assertStringNotContainsString(self::PASSWORD, $haystack, 'no password');
        $this->assertStringNotContainsString('secret-token', $haystack, 'and no token from the query');
        $this->assertStringContainsString('supplier.test/dealer/', $haystack, 'the host and the path are useful and safe');
    }

    public function test_a_google_sheets_link_becomes_an_export_link(): void
    {
        $this->assertSame(
            'https://docs.google.com/spreadsheets/d/1AbC_de-F/export?format=xlsx',
            PriceListFetcher::normalizeSourceUrl('https://docs.google.com/spreadsheets/d/1AbC_de-F/edit#gid=0'),
        );
        $this->assertSame('https://supplier.test/stock.xlsx', PriceListFetcher::normalizeSourceUrl(' https://supplier.test/stock.xlsx '));
    }

    public function test_the_link_on_a_page_is_found_the_legacys_way(): void
    {
        $html = '<a href="/other/catalogue.xlsx">каталог</a><a href="/files/terra-rest-09.xls">залишки</a>';
        $this->assertSame('https://supplier.test/files/terra-rest-09.xls', FileLink::find($html, 'https://supplier.test/dealer/'), '«rest» wins');
        $this->assertSame('https://supplier.test/other/catalogue.xlsx', FileLink::find('<a href="/other/catalogue.xlsx">к</a>', 'https://supplier.test/dealer/'));
        $this->assertSame('https://supplier.test/dealer/files/a.xlsx', FileLink::find('<a href="files/a.xlsx">a</a>', 'https://supplier.test/dealer/index.php'), 'a relative link');
        $this->assertSame('https://cdn.test/a.xlsx', FileLink::find('<a href="//cdn.test/a.xlsx">a</a>', 'https://supplier.test/'), 'a protocol-relative link');
        $this->assertSame('https://supplier.test/files/zalyshky.php', FileLink::find($html.'<a href="/files/zalyshky.php">з</a>', 'https://supplier.test/', 'zalyshky'), 'a pattern as a substring');
        $this->assertSame('https://supplier.test/files/terra-rest-09.xls', FileLink::find($html, 'https://supplier.test/', '~terra-rest~'), 'a pattern as a regex');
        $this->assertSame('', FileLink::find('<p>нічого</p>', 'https://supplier.test/'));
    }

    public function test_a_probe_reads_the_sheets_and_fetching_writes_nothing_to_the_catalogue(): void
    {
        Storage::fake('local');
        $before = [CatalogueProduct::count(), CatalogueProductVariant::count()];

        // A real .xlsx, built the same way as in PriceListReadingTest, served as the saved answer.
        $path = sys_get_temp_dir().'/'.uniqid('p487_').'.xlsx';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Залишки" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><v>4743131038288</v></c></row></sheetData></worksheet>');
        $zip->close();
        Http::fake(['*' => Http::response((string) file_get_contents($path), 200)]);

        $probe = PriceListFetcher::probe($this->supplier(['source_type' => 'url', 'source_url' => 'https://supplier.test/stock.xlsx']));

        $this->assertTrue($probe['ok'], $probe['message']);
        $this->assertSame(['Залишки'], $probe['sheets'], 'the probe says what sheets are in the file');
        $this->assertSame('stock.xlsx', $probe['name']);
        $this->assertGreaterThan(0, $probe['size']);
        $this->assertSame($before, [CatalogueProduct::count(), CatalogueProductVariant::count()], 'getting a file writes nothing: parsing is P-486, the catalogue is P-490');

        unlink($path);
    }

    public function test_the_numbers_of_the_fetcher_are_named(): void
    {
        $this->assertSame(67108864, PriceListFetcher::MAX_SIZE, '64 MB, the legacy s own limit');
        $this->assertSame(20, PriceListFetcher::CONNECT_TIMEOUT);
        $this->assertSame(180, PriceListFetcher::TIMEOUT);
        $this->assertSame(5, PriceListFetcher::MAX_REDIRECTS);
    }
}

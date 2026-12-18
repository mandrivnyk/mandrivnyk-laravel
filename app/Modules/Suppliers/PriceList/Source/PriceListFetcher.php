<?php

namespace App\Modules\Suppliers\PriceList\Source;

use App\Modules\Suppliers\Enums\StockSyncAuth;
use App\Modules\Suppliers\Enums\StockSyncSource;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\SheetReader;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * P-487: how the price list GETS here - carried over from `shopStocksyncFetcher` (553 lines, 15 of them
 * Webasyst's). Three sources and three ways in, and nothing beyond that: the file is handed to
 * {@see SheetReader} (P-486) and nothing is parsed, matched or written here.
 *
 * ```
 * upload   the file was chosen by hand; it is KEPT (SavedPriceFile), so the next run has it
 * folder   a folder on the server - the supplier puts the file there itself; the newest one is taken
 * url      a link, and three ways in: none, HTTP Basic, or a FORM with a cookie
 * ```
 *
 * `form` is the most fragile thing in the module: it depends on someone else's login page, which may
 * change at any moment without telling us. That is why a refused login is its own reason
 * ({@see FetchReason::LoginRefused}) and never «the file is not there».
 *
 * CREDENTIALS. The login, the password and the auth url never leave this class: every url in a message
 * passes through {@see self::safeUrl()}, which drops the userinfo AND the query (a token lives there),
 * nothing is written to the log, and no exception of the HTTP client is re-thrown as it came - it is
 * turned into a {@see FetchFailure} with a reason and a safe detail.
 *
 * NUMBERS, as the card asks for them by name: connect 20 s, the whole request 180 s, at most 5
 * redirects, and 64 MB of content ({@see self::MAX_SIZE}) - the legacy's own four.
 */
class PriceListFetcher
{
    public const MAX_SIZE = 67108864; // 64 MB

    public const CONNECT_TIMEOUT = 20;

    public const TIMEOUT = 180;

    public const MAX_REDIRECTS = 5;

    private const USER_AGENT = 'Mozilla/5.0 (compatible; mandrivnyk stocksync)';

    private const TEMPORARY = 'suppliers/tmp';

    /**
     * @param  string|null  $uploadedPath  a file just chosen by hand (the `upload` source)
     */
    public static function fetch(StockSyncSupplier $supplier, ?string $uploadedPath = null, ?string $uploadedName = null): FetchedFile
    {
        return match ($supplier->source_type) {
            StockSyncSource::Folder => self::fromFolder($supplier),
            StockSyncSource::Url => self::fromUrl($supplier),
            default => self::fromUpload($supplier, $uploadedPath, $uploadedName),
        };
    }

    /**
     * Checking the source WITHOUT importing: does a file turn up, and what sheets are in it. The media
     * feed (`media_url`) is deliberately not probed here - P-487's boundary says media is other work.
     *
     * @return array{ok: bool, reason: string, message: string, name: string, size: int, sheets: list<string>}
     */
    public static function probe(StockSyncSupplier $supplier): array
    {
        $result = ['ok' => false, 'reason' => '', 'message' => '', 'name' => '', 'size' => 0, 'sheets' => []];
        if ($supplier->source_type === StockSyncSource::Upload && SavedPriceFile::get($supplier) === null) {
            $result['message'] = __('Джерело — завантаження файлу руками, і збереженого файлу ще немає.');
            $result['reason'] = FetchReason::NoSavedUpload->value;

            return $result;
        }

        $file = null;
        try {
            $file = self::fetch($supplier);
            $result['name'] = $file->name;
            $result['size'] = $file->size();
            $result['sheets'] = SheetReader::open($file->path)->sheetNames();
            $result['ok'] = true;
            $result['message'] = __('Файл прочитано.');
        } catch (FetchFailure $failure) {
            $result['reason'] = $failure->reason->value;
            $result['message'] = $failure->translated();
        } catch (Throwable $other) {
            // A reader's own complaint (a damaged archive, no workbook.xml): the file arrived, so this
            // is not a fetch reason, and the sentence is the reader's.
            $result['message'] = $other->getMessage();
        } finally {
            $file?->cleanup();
        }

        return $result;
    }

    /**
     * The `upload` source: a file chosen now is kept as this supplier's price list; otherwise the one
     * kept earlier is used. That is how one upload serves the next runs until a new file is chosen.
     */
    private static function fromUpload(StockSyncSupplier $supplier, ?string $path, ?string $name): FetchedFile
    {
        if ($path !== null) {
            if (! is_file($path) || ! is_readable($path)) {
                throw new FetchFailure(FetchReason::UploadFailed);
            }
            $name = basename($name ?? $path);
            self::assertExtension($name);

            return SavedPriceFile::put($supplier, $path, $name);
        }

        $saved = SavedPriceFile::get($supplier);
        if ($saved !== null) {
            return $saved;
        }

        throw new FetchFailure(FetchReason::NoSavedUpload);
    }

    private static function fromFolder(StockSyncSupplier $supplier): FetchedFile
    {
        $path = trim((string) $supplier->source_path);
        if ($path === '') {
            throw new FetchFailure(FetchReason::NoSource);
        }
        if (is_dir($path)) {
            $found = [];
            foreach (['xlsx', 'xls', 'yml', 'xml'] as $extension) {
                $found = array_merge($found, (array) glob(rtrim($path, '/\\').DIRECTORY_SEPARATOR.'*.'.$extension));
            }
            $found = array_values(array_filter($found, 'is_file'));
            if ($found === []) {
                throw new FetchFailure(FetchReason::EmptyFolder, 'Тека: '.$path);
            }
            // The newest file - that is what suits a run by the clock.
            usort($found, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
            $path = $found[0];
        }
        if (! is_file($path) || ! is_readable($path)) {
            throw new FetchFailure(FetchReason::NoFile, 'Шлях: '.$path);
        }
        self::assertExtension($path);

        return new FetchedFile($path, basename($path));
    }

    private static function fromUrl(StockSyncSupplier $supplier): FetchedFile
    {
        $url = self::normalizeSourceUrl((string) $supplier->source_url);
        if ($url === '') {
            throw new FetchFailure(FetchReason::NoSource);
        }
        if (! preg_match('~^https?://~i', $url)) {
            throw new FetchFailure(FetchReason::NotHttp);
        }

        // P-514: before the first request. A profile whose credentials have not been entered yet
        // (and the import brings all five in exactly that state) would otherwise POST an empty
        // password to the supplier's login form and read the refusal as «login refused» - a true
        // sentence about a request that should never have been made.
        self::assertCredentials($supplier);

        $jar = new CookieJar;
        if (self::authType($supplier) === StockSyncAuth::Form) {
            self::formLogin($supplier, $jar);
        }
        $content = self::request($supplier, $url, $jar);
        if ($content === '') {
            // Before the search for a link: an empty answer and a page without a link are two
            // different things, and the legacy's own «порожня відповідь» was unreachable here.
            throw new FetchFailure(FetchReason::EmptyResponse);
        }

        // An Excel file straight away - take it. Otherwise this is an HTML page (Terra's dealer
        // section): find the link to the file on it and download that with the same cookies.
        if (! self::looksLikeSpreadsheet($content)) {
            $pattern = (string) (($supplier->auth_extra['link_pattern'] ?? '') ?: '');
            $fileUrl = FileLink::find($content, $url, $pattern);
            if ($fileUrl === '') {
                // A login page where a file was expected IS a refused login when we tried to log in.
                throw new FetchFailure(self::authType($supplier) === StockSyncAuth::None
                    ? FetchReason::NoLinkOnPage
                    : FetchReason::LoginRefused);
            }
            $url = $fileUrl;
            $content = self::request($supplier, $fileUrl, $jar);
        }

        if ($content === '') {
            throw new FetchFailure(FetchReason::EmptyResponse);
        }
        if (! self::looksLikeSpreadsheet($content)) {
            throw new FetchFailure(self::authType($supplier) === StockSyncAuth::None
                ? FetchReason::NotASpreadsheet
                : FetchReason::LoginRefused);
        }

        // The name from the url; without a usable extension it is decided by the signature.
        $name = basename((string) parse_url($url, PHP_URL_PATH));
        if ($name === '' || ! SheetReader::isSupported($name)) {
            $name = $supplier->code.(str_starts_with($content, 'PK') ? '.xlsx' : '.xls');
        }
        $target = self::temporaryPath($name);
        if (@file_put_contents($target, $content) === false) {
            throw new FetchFailure(FetchReason::CannotSave);
        }

        return new FetchedFile($target, $name, temporary: true);
    }

    /**
     * The form may be on the price list page itself - then `auth_url` is left empty on purpose.
     *
     * P-660: the login page is FETCHED FIRST, and not out of politeness. A Laravel login form (Arnica's
     * is one) carries a one-time `_token` in a hidden input and ties it to the session cookie, so a POST
     * of {login, password} alone is refused - and then the price list page answers with the login form
     * again, which this class truthfully, and uselessly, calls {@see FetchReason::LoginRefused}. The GET
     * brings both halves at once: the cookie lands in the SAME jar, the token goes into the fields. A
     * static token in `extra_fields` cannot stand in for it - it is spent with its session.
     *
     * A page with no token leaves the POST exactly as it was, and a GET that fails is not fatal for the
     * same reason: the four form entrances we already have carry no token at all, and one of them has
     * answered 405 before now (P-532). Nothing is lost by going on - the POST right after speaks to the
     * same host and reports its own failure.
     */
    private static function formLogin(StockSyncSupplier $supplier, CookieJar $jar): void
    {
        $extra = (array) ($supplier->auth_extra ?? []);
        $url = trim((string) $supplier->auth_url) !== '' ? (string) $supplier->auth_url : (string) $supplier->source_url;
        if (trim($url) === '') {
            throw new FetchFailure(FetchReason::NoLoginUrl);
        }

        $fields = [];
        // The login is optional: Terra's entrance is a password alone, with no login field.
        if (! empty($extra['login_field']) && (string) $supplier->auth_login !== '') {
            $fields[$extra['login_field']] = (string) $supplier->auth_login;
        }
        $fields[$extra['password_field'] ?? 'password'] = (string) $supplier->auth_password;
        foreach ((array) ($extra['extra_fields'] ?? []) as $name => $value) {
            $fields[$name] = $value;
        }

        // Last, so that it beats a stale value someone once wrote into `extra_fields` by hand.
        $field = (string) (($extra['token_field'] ?? '') ?: '_token');
        $token = self::formToken(self::loginPage($supplier, $url, $jar), $field);
        if ($token !== '') {
            $fields[$field] = $token;
        }

        self::request($supplier, $url, $jar, $fields);
    }

    /** The login page, for its cookie and its token. Any failure here is no failure at all - see above. */
    private static function loginPage(StockSyncSupplier $supplier, string $url, CookieJar $jar): string
    {
        try {
            return self::request($supplier, $url, $jar);
        } catch (FetchFailure) {
            return '';
        }
    }

    /**
     * The form's own anti-forgery token: the hidden input named `$field` (`_token` unless the profile
     * says otherwise), and failing that the `<meta name="csrf-token">` a framework prints for its own
     * scripts. The attributes are read one by one rather than matched as a whole tag, because their
     * ORDER in the markup is nobody's promise - `value` before `name` is as valid as the other way.
     */
    private static function formToken(string $html, string $field): string
    {
        if ($html === '' || $field === '') {
            return '';
        }

        preg_match_all('~<input\b[^>]*>~i', $html, $inputs);
        foreach ($inputs[0] as $tag) {
            if (self::attribute($tag, 'name') === $field && self::attribute($tag, 'value') !== '') {
                return self::attribute($tag, 'value');
            }
        }

        preg_match_all('~<meta\b[^>]*>~i', $html, $metas);
        foreach ($metas[0] as $tag) {
            if (strcasecmp(self::attribute($tag, 'name'), 'csrf-token') === 0 && self::attribute($tag, 'content') !== '') {
                return self::attribute($tag, 'content');
            }
        }

        return '';
    }

    /** One attribute of one tag, quoted either way or not at all; `data-name` is not `name`. */
    private static function attribute(string $tag, string $name): string
    {
        $pattern = '~(?<![\w-])'.preg_quote($name, '~').'\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i';
        if (preg_match($pattern, $tag, $found) !== 1) {
            return '';
        }
        foreach ([2, 3, 4] as $group) {
            if (($found[$group] ?? '') !== '') {
                return html_entity_decode($found[$group], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return '';
    }

    /** @param  array<string, mixed>|null  $post */
    private static function request(StockSyncSupplier $supplier, string $url, CookieJar $jar, ?array $post = null): string
    {
        $extra = (array) ($supplier->auth_extra ?? []);
        $request = Http::withUserAgent(self::USER_AGENT)
            ->withHeaders((array) ($extra['headers'] ?? []))
            ->withOptions(['cookies' => $jar, 'allow_redirects' => ['max' => self::MAX_REDIRECTS]])
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT);

        if (self::authType($supplier) === StockSyncAuth::Basic) {
            $request = $request->withBasicAuth((string) $supplier->auth_login, (string) $supplier->auth_password);
        }

        try {
            $response = $post === null ? $request->get($url) : $request->asForm()->post($url, $post);
        } catch (ConnectionException $broken) {
            // The client's own message may carry the url with its credentials - it never travels on.
            throw new FetchFailure(FetchReason::Transport, self::safeUrl($url));
        }

        if ($response->status() >= 400) {
            throw new FetchFailure(FetchReason::HttpStatus, 'Код '.$response->status().', '.self::safeUrl($url));
        }
        $body = $response->body();
        if (strlen($body) > self::MAX_SIZE) {
            throw new FetchFailure(FetchReason::TooBig, round(strlen($body) / 1048576).' МБ, межа '.round(self::MAX_SIZE / 1048576).' МБ.');
        }

        return $body;
    }

    /**
     * Google Sheets: a link to the document (edit/view) becomes a direct link to the .xlsx export. The
     * sheet is chosen by the profile's number, as for any file; the document must be readable by link,
     * or Google answers with its login page.
     */
    public static function normalizeSourceUrl(string $url): string
    {
        $url = trim($url);
        if (preg_match('~^(https?://docs\.google\.com/spreadsheets/d/)([a-zA-Z0-9_\-]+)~', $url, $found)) {
            return $found[1].$found[2].'/export?format=xlsx';
        }

        return $url;
    }

    /** .xlsx is a ZIP («PK»), .xls is OLE2, YML is XML. An HTML login page is none of the three. */
    public static function looksLikeSpreadsheet(string $content): bool
    {
        if (strlen($content) < 8) {
            return false;
        }
        if (str_starts_with($content, 'PK') || str_starts_with($content, "\xD0\xCF\x11\xE0")) {
            return true;
        }
        $head = ltrim(substr($content, 0, 512), "\xEF\xBB\xBF \t\r\n");

        return stripos($head, '<?xml') === 0 || stripos(substr($content, 0, 4096), 'yml_catalog') !== false;
    }

    /**
     * A url fit to be printed: the scheme, the host, the PORT and the path, and nothing else. The
     * userinfo («https://login:password@…») and the query (where a token lives) are dropped - a message,
     * a log and a report must never carry a third party's credential (CLAUDE.md).
     *
     * P-532: the port is kept, and that is not a loosening. A port is not a secret, and without it the
     * message names an address we did not call: on 28.10 a 405 from tramp was printed against
     * «https://24.ecomm.plus/…» while the request had gone to «…:8080/…», and the owner spent the time
     * on the wrong address. A message that misnames what it did is worse than no message.
     */
    public static function safeUrl(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return '(адреса не розібрана)';
        }

        return ($parts['scheme'] ?? 'http').'://'.$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '');
    }

    /**
     * P-514: an entrance that needs a password and has none is not a failed login - it is a profile
     * nobody has finished. Form entry may be a password alone (Terra's is), so the login is not
     * required; basic auth needs both.
     */
    private static function assertCredentials(StockSyncSupplier $supplier): void
    {
        $password = (string) ($supplier->auth_password ?? '');
        $login = (string) ($supplier->auth_login ?? '');

        $missing = match (self::authType($supplier)) {
            StockSyncAuth::Form => trim($password) === '',
            StockSyncAuth::Basic => trim($password) === '' || trim($login) === '',
            default => false,
        };
        if ($missing) {
            throw new FetchFailure(FetchReason::NoCredentials);
        }
    }

    /** A profile that has not been read back from the database carries no auth type at all; none is none. */
    private static function authType(StockSyncSupplier $supplier): StockSyncAuth
    {
        return $supplier->auth_type ?? StockSyncAuth::None;
    }

    private static function assertExtension(string $name): void
    {
        if (! SheetReader::isSupported($name)) {
            throw new FetchFailure(FetchReason::BadExtension, basename($name));
        }
    }

    private static function temporaryPath(string $name): string
    {
        $safe = (string) preg_replace('~[^a-zA-Z0-9._-]~', '_', $name);
        $relative = self::TEMPORARY.'/'.uniqid('stocksync_', false).'_'.$safe;
        Storage::disk('local')->put($relative, '');

        return Storage::disk('local')->path($relative);
    }
}

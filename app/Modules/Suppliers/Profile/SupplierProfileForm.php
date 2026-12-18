<?php

namespace App\Modules\Suppliers\Profile;

use App\Modules\Suppliers\Enums\StockSyncAuth;
use App\Modules\Suppliers\Enums\StockSyncMatchKey;
use App\Modules\Suppliers\Enums\StockSyncMatchTarget;
use App\Modules\Suppliers\Enums\StockSyncQuantity;
use App\Modules\Suppliers\Enums\StockSyncRound;
use App\Modules\Suppliers\Enums\StockSyncSource;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\ColumnMap;
use App\Modules\Suppliers\PriceList\XlsxFile;

/**
 * P-520: what the profile form reads from a record and what it writes back - the legacy's
 * `shopStocksyncSupplierPolicy::defaults()` and `sanitize()` (lib/classes/shopStocksyncSupplierPolicy.class.php),
 * carried over rule by rule, WITHOUT the Filament in it so that a test can drive it with plain arrays.
 *
 * The legacy's form is one JS object (`draft`) that is loaded whole from the database and sent back whole.
 * Ours cannot be: a field the form hides (the form-login fields of a profile that is not `form`, the
 * file link of a profile that is not `url`) is not sent at all. So {@see self::attributes()} starts from
 * what is stored and lays the form's answers over it - the same result the legacy gets from a draft that
 * still carries the hidden values.
 *
 * THE SECRETS. The password is never read here: the form's `new_password` is the only way in, and an empty
 * one means "leave it". `auth_extra` is split (docs/tasks/P-520): the three keys the legacy shows as
 * ordinary fields (`login_field`, `password_field`, `link_pattern`) are in the form's state; every other
 * key stays in the record, is not rendered, and is not overwritten by a save - it is MERGED, not replaced,
 * which the legacy's `sanitizeAuthExtra()` (it rebuilds the object from five known keys) would not do.
 */
class SupplierProfileForm
{
    /** The three keys of `auth_extra` that are ordinary fields. Anything else in it is not ours to show. */
    public const VISIBLE_EXTRA = ['login_field', 'password_field', 'link_pattern'];

    public const DEFAULT_USED_MULTIPLIER = 0.7;

    public const DEFAULT_USED_ROUND = 100;

    public const SHORT_SIDE_NEVER = 'never';

    public const SHORT_SIDE_SLEEPING_BAGS = 'sleeping_bags';

    public const SHORT_SIDE_ALWAYS = 'always';

    /** @return array<string, string> */
    /**
     * P-680: the label maps above stay in Ukrainian, and THAT is deliberate. `sanitize()` reads them
     * to decide whether a stored value is a known one (`isset(self::sourceTypes()[...])`), and it runs
     * where there is no application at all - `tests/Unit/SupplierProfileRulesTest` is plain PHPUnit on
     * plain arrays, and `__()` there dies with «Target class [translator] does not exist».
     *
     * So the words are translated where they are SHOWN, by this one helper, and the rules keep reading
     * raw keys. Same split as `FetchReason::sentence()`/`translated()`.
     *
     * @param  array<string, string>  $map
     * @return array<string, string>
     */
    public static function translated(array $map): array
    {
        return array_map(static fn (string $text): string => __($text), $map);
    }

    public static function shortSideModes(): array
    {
        return [
            self::SHORT_SIDE_NEVER => 'Ніколи (L/R завжди є розміром)',
            self::SHORT_SIDE_SLEEPING_BAGS => 'Лише для спальників',
            self::SHORT_SIDE_ALWAYS => 'Завжди (L/R — лівий/правий)',
        ];
    }

    /** @return array<string, string> */
    public static function columnLabels(): array
    {
        return [
            'barcode' => 'Штрихкод',
            'vendor_code' => 'Артикул постачальника',
            'name' => 'Назва',
            'brand' => 'Бренд',
            'color' => 'Колір',
            'size' => 'Розмір',
            'price' => 'Ціна (РРЦ)',
            'price_opt' => 'Ціна закупівлі',
            'quantity' => 'Кількість',
        ];
    }

    /** @return array<string, string> */
    public static function sourceTypes(): array
    {
        return [
            StockSyncSource::Upload->value => 'Завантаження файлу в адмінці',
            StockSyncSource::Folder->value => 'Папка на сервері',
            StockSyncSource::Url->value => 'Завантаження за посиланням',
        ];
    }

    /** @return array<string, string> */
    public static function authTypes(): array
    {
        return [
            StockSyncAuth::None->value => 'Без авторизації',
            StockSyncAuth::Basic->value => 'HTTP Basic',
            StockSyncAuth::Form->value => 'Форма входу на сайті постачальника',
        ];
    }

    /** @return array<string, string> */
    public static function matchTargets(): array
    {
        return [
            StockSyncMatchTarget::ScanBarcode->value => 'Штрихкод (плагін «Сканер штрихкодів»)',
            StockSyncMatchTarget::Sku->value => 'Артикул SKU',
        ];
    }

    /** @return array<string, string> */
    public static function matchFields(): array
    {
        return [
            StockSyncMatchKey::Barcode->value => 'Штрихкод',
            StockSyncMatchKey::VendorCode->value => 'Артикул постачальника',
        ];
    }

    /** @return array<string, string> */
    public static function quantityModes(): array
    {
        return [
            StockSyncQuantity::Number->value => 'Число з колонки',
            StockSyncQuantity::Flag->value => 'Позначка: непорожня комірка — товар є',
            StockSyncQuantity::Marker->value => 'За фразою: комірка дорівнює фразі «є в наявності»',
            StockSyncQuantity::Constant->value => 'Стала кількість для всього файлу залишків',
        ];
    }

    /** @return array<string, string> */
    public static function roundModes(): array
    {
        return [
            StockSyncRound::File->value => 'Як у файлі (без зміни, лише знаки після коми)',
            StockSyncRound::Nearest->value => 'До найближчого кроку',
            StockSyncRound::Up->value => 'Вгору до кроку',
            StockSyncRound::Down->value => 'Вниз до кроку',
        ];
    }

    /** `defaultColumnMap()` of the legacy. */
    public static function defaultColumnMap(): array
    {
        $map = [
            'match' => StockSyncMatchKey::Barcode->value,
            'match_target' => StockSyncMatchTarget::ScanBarcode->value,
            'quantity_mode' => StockSyncQuantity::Number->value,
            'price_round_mode' => StockSyncRound::File->value,
            'price_round_step' => 1,
        ];
        foreach (ColumnMap::FIELDS as $field) {
            $map[$field] = null;
        }

        return $map;
    }

    public static function defaultVariantRules(): array
    {
        return ['color_aliases' => [], 'short_side_mode' => self::SHORT_SIDE_SLEEPING_BAGS, 'brand_overrides' => []];
    }

    /**
     * `defaults()` of the legacy - the blank "Новий постачальник". NB the four switches are OFF here
     * (the legacy's own reason: syncing would overwrite rental cards), although the TABLE's defaults are on.
     */
    public static function defaults(): array
    {
        return [
            'code' => '', 'name' => '', 'is_enabled' => true, 'sort' => 0,
            'source_type' => StockSyncSource::Upload->value, 'source_path' => '', 'source_url' => '', 'media_url' => '',
            'auth_type' => StockSyncAuth::None->value, 'auth_login' => '', 'auth_url' => '',
            'auth_extra' => ['login_field' => 'login', 'password_field' => 'password', 'link_pattern' => '', 'extra_fields' => [], 'headers' => []],
            'sheet_index' => 0, 'skip_rows' => 0,
            'column_map' => self::defaultColumnMap(), 'brands' => [], 'variant_rules' => self::defaultVariantRules(), 'attribute_map' => [],
            'price_multiplier' => 1, 'price_round' => 0, 'default_quantity' => 0,
            'update_price' => false, 'update_stock' => false, 'zero_missing' => false,
            'used_update' => false, 'used_multiplier' => self::DEFAULT_USED_MULTIPLIER, 'used_round' => self::DEFAULT_USED_ROUND,
        ];
    }

    /**
     * What the form shows for a record (null: a new profile). Built whole and by name - never by pouring the
     * record's attributes in - so nothing the form does not name can reach the page.
     *
     * @param  list<string>  $catalogueBrands  the values of the catalogue's "Бренд" feature
     * @return array<string, mixed>
     */
    public static function state(?StockSyncSupplier $record, array $catalogueBrands = []): array
    {
        $profile = $record === null ? self::defaults() : self::stored($record);
        $extra = (array) $profile['auth_extra'];
        $rules = self::sanitizeVariantRules($profile['variant_rules']);

        return [
            'name' => (string) $profile['name'],
            'code' => (string) $profile['code'],
            'is_enabled' => (bool) $profile['is_enabled'],
            'sort' => (int) $profile['sort'],
            'source_type' => (string) $profile['source_type'],
            'source_path' => (string) $profile['source_path'],
            'source_url' => (string) $profile['source_url'],
            'auth_type' => (string) $profile['auth_type'],
            'auth_login' => (string) $profile['auth_login'],
            'auth_url' => (string) $profile['auth_url'],
            'auth_extra' => [
                'login_field' => (string) ($extra['login_field'] ?? 'login'),
                'password_field' => (string) ($extra['password_field'] ?? 'password'),
                'link_pattern' => (string) ($extra['link_pattern'] ?? ''),
            ],
            'media_url' => (string) $profile['media_url'],
            'sheet_index' => (int) $profile['sheet_index'],
            'skip_rows' => (int) $profile['skip_rows'],
            'column_map' => self::columnMapState((array) $profile['column_map']),
            'default_quantity' => (int) $profile['default_quantity'],
            'price_multiplier' => self::number($profile['price_multiplier']),
            'price_round' => (int) $profile['price_round'],
            'update_stock' => (bool) $profile['update_stock'],
            'update_price' => (bool) $profile['update_price'],
            'zero_missing' => (bool) $profile['zero_missing'],
            'color_aliases_text' => implode("\n", array_map(
                fn ($alias, $color) => $alias.'='.$color,
                array_keys($rules['color_aliases']),
                $rules['color_aliases'],
            )),
            'short_side_mode' => $rules['short_side_mode'],
            'brand_overrides_text' => self::overridesText($rules),
            'used_update' => (bool) $profile['used_update'],
            'used_multiplier' => self::number($profile['used_multiplier']),
            'used_round' => (int) $profile['used_round'],
            'brands' => self::normalizeBrands(self::sanitizeBrands($profile['brands']), $catalogueBrands),
            'attribute_map_rows' => self::attributeMapRows($profile['attribute_map']),
        ];
    }

    /**
     * The columns to write for what the form answered. `$answers` holds only the fields that were SHOWN.
     * The password is not in the result unless `new_password` was typed.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    public static function attributes(array $answers, ?StockSyncSupplier $existing = null): array
    {
        $draft = $existing === null ? self::defaults() : self::stored($existing);

        foreach ([
            'code', 'name', 'is_enabled', 'sort', 'source_type', 'source_path', 'source_url', 'media_url',
            'auth_type', 'auth_login', 'auth_url', 'sheet_index', 'skip_rows', 'default_quantity',
            'price_multiplier', 'price_round', 'update_stock', 'update_price', 'zero_missing',
            'used_update', 'used_multiplier', 'used_round',
        ] as $key) {
            if (array_key_exists($key, $answers)) {
                $draft[$key] = $answers[$key];
            }
        }
        if (isset($answers['column_map']) && is_array($answers['column_map'])) {
            $draft['column_map'] = array_merge((array) $draft['column_map'], $answers['column_map']);
        }
        if (isset($answers['auth_extra']) && is_array($answers['auth_extra'])) {
            // MERGED over what is stored: extra_fields, headers and any key we have never named stay as they are.
            $draft['auth_extra'] = array_merge((array) $draft['auth_extra'], array_intersect_key($answers['auth_extra'], array_flip(self::VISIBLE_EXTRA)));
        }
        if (array_key_exists('brands', $answers)) {
            $draft['brands'] = $answers['brands'];
        }
        if (array_key_exists('attribute_map_rows', $answers)) {
            $draft['attribute_map'] = $answers['attribute_map_rows'];
        }
        if (array_key_exists('color_aliases_text', $answers) || array_key_exists('short_side_mode', $answers) || array_key_exists('brand_overrides_text', $answers)) {
            $stored = self::sanitizeVariantRules($draft['variant_rules']);
            $draft['variant_rules'] = [
                'color_aliases' => $answers['color_aliases_text'] ?? $stored['color_aliases'],
                'short_side_mode' => $answers['short_side_mode'] ?? $stored['short_side_mode'],
                // The legacy: the text, when it is there, wins over the stored overrides.
                'brand_overrides_text' => $answers['brand_overrides_text'] ?? self::overridesText($stored),
            ];
        }

        $clean = self::sanitize($draft);

        $password = $answers['new_password'] ?? null;
        if (is_string($password) && $password !== '') {
            $clean['auth_password'] = $password;
        }

        return $clean;
    }

    /** `sanitize()` of the legacy, in our column names. */
    public static function sanitize(array $profile): array
    {
        $profile['code'] = preg_replace('~[^a-z0-9_]~', '', strtolower((string) $profile['code']));
        $profile['name'] = trim((string) $profile['name']);
        if ($profile['name'] === '') {
            $profile['name'] = $profile['code'];
        }
        $profile['is_enabled'] = ! empty($profile['is_enabled']);
        $profile['sort'] = max(0, (int) $profile['sort']);

        if (! isset(self::sourceTypes()[(string) $profile['source_type']])) {
            $profile['source_type'] = StockSyncSource::Upload->value;
        }
        if (! isset(self::authTypes()[(string) $profile['auth_type']])) {
            $profile['auth_type'] = StockSyncAuth::None->value;
        }
        foreach (['source_path', 'source_url', 'media_url', 'auth_url', 'auth_login'] as $key) {
            $profile[$key] = trim((string) $profile[$key]);
        }

        $profile['auth_extra'] = self::sanitizeAuthExtra($profile['auth_extra']);

        $profile['sheet_index'] = max(0, (int) $profile['sheet_index']);
        $profile['skip_rows'] = max(0, (int) $profile['skip_rows']);
        $profile['price_multiplier'] = (float) str_replace(',', '.', (string) $profile['price_multiplier']);
        if ($profile['price_multiplier'] <= 0) {
            $profile['price_multiplier'] = 1;
        }
        $profile['price_round'] = max(0, min(4, (int) $profile['price_round']));
        $profile['default_quantity'] = max(0, (int) $profile['default_quantity']);
        foreach (['update_price', 'update_stock', 'zero_missing', 'used_update'] as $key) {
            $profile[$key] = ! empty($profile[$key]);
        }
        $profile['used_multiplier'] = (float) str_replace(',', '.', (string) $profile['used_multiplier']);
        if ($profile['used_multiplier'] <= 0) {
            $profile['used_multiplier'] = self::DEFAULT_USED_MULTIPLIER;
        }
        $profile['used_round'] = max(0, (int) $profile['used_round']);

        $profile['column_map'] = self::sanitizeColumnMap($profile['column_map']);
        $profile['brands'] = self::sanitizeBrands($profile['brands']);
        $profile['variant_rules'] = self::sanitizeVariantRules($profile['variant_rules']);
        $profile['attribute_map'] = self::sanitizeAttributeMap($profile['attribute_map'] ?? []);

        return $profile;
    }

    /**
     * P-686: the supplier's characteristic names mapped to catalogue attribute codes. Takes either the stored
     * object (`param => code`) or the form's rows (`[['param' => .., 'attribute' => ..], ..]`); a row with an
     * empty name or no attribute is dropped, and when a name repeats the FIRST row wins.
     *
     * @return array<string, string>
     */
    public static function sanitizeAttributeMap(mixed $map): array
    {
        if (! is_array($map)) {
            return [];
        }
        $clean = [];
        foreach ($map as $key => $row) {
            if (is_array($row)) {
                [$param, $code] = [$row['param'] ?? '', $row['attribute'] ?? ''];
            } else {
                [$param, $code] = [$key, $row];
            }
            $param = is_string($param) || is_int($param) ? trim((string) $param) : '';
            $code = is_string($code) ? trim($code) : '';
            if ($param !== '' && $code !== '' && ! array_key_exists($param, $clean)) {
                $clean[$param] = $code;
            }
        }

        return $clean;
    }

    /** @return list<array{param: string, attribute: string}> */
    private static function attributeMapRows(mixed $map): array
    {
        $rows = [];
        foreach (self::sanitizeAttributeMap($map) as $param => $code) {
            $rows[] = ['param' => (string) $param, 'attribute' => $code];
        }

        return $rows;
    }

    /** `sanitizeColumnMap()` of the legacy. A column may be a number or a letter: 3 and 'D' are the same column. */
    public static function sanitizeColumnMap(mixed $map): array
    {
        if (is_string($map)) {
            $decoded = json_decode($map, true);
            $map = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($map)) {
            $map = [];
        }
        $clean = self::defaultColumnMap();
        foreach (ColumnMap::FIELDS as $field) {
            if (array_key_exists($field, $map)) {
                $clean[$field] = XlsxFile::normalizeColumn($map[$field]);
            }
        }
        $clean['match'] = ($map['match'] ?? null) === StockSyncMatchKey::VendorCode->value
            ? StockSyncMatchKey::VendorCode->value : StockSyncMatchKey::Barcode->value;
        $clean['match_target'] = ($map['match_target'] ?? null) === StockSyncMatchTarget::Sku->value
            ? StockSyncMatchTarget::Sku->value : StockSyncMatchTarget::ScanBarcode->value;
        $clean['quantity_mode'] = isset($map['quantity_mode']) && isset(self::quantityModes()[$map['quantity_mode']])
            ? $map['quantity_mode'] : StockSyncQuantity::Number->value;
        $clean['price_round_mode'] = isset($map['price_round_mode']) && isset(self::roundModes()[$map['price_round_mode']])
            ? $map['price_round_mode'] : StockSyncRound::File->value;
        $clean['price_round_step'] = isset($map['price_round_step']) ? max(1, (int) $map['price_round_step']) : 1;
        // P-661: kept as the person typed it - the splitting and the folding are the reader's
        // ({@see ColumnMap::markers()}), and a profile that keeps the typing can be read back and edited.
        $lines = is_array($map['stock_markers'] ?? null)
            ? array_map('strval', $map['stock_markers'])
            : (preg_split('~\R~u', (string) ($map['stock_markers'] ?? '')) ?: []);
        // Line by line, not as one string: the edges of EVERY line go, and nothing inside a line is
        // touched - a comma on a line separates two phrases for the reader, and that is the reader's
        // business ({@see ColumnMap::markers()}), not the store's.
        $markers = implode("\n", array_filter(array_map('trim', $lines), fn (string $one): bool => $one !== ''));
        // Written ONLY when there is something to write, and the key is absent otherwise. It is a NEW key:
        // a profile saved without being touched must come back as it was, key for key - which is the one
        // thing SupplierProfileScreenTest guards here, and it caught this on its first run.
        if ($markers !== '') {
            $clean['stock_markers'] = $markers;
        }

        // Nothing to count a number from: the constant mode, not column 0 by accident.
        if ($clean['quantity'] === null && $clean['quantity_mode'] !== StockSyncQuantity::Constant->value) {
            $clean['quantity_mode'] = StockSyncQuantity::Constant->value;
        }
        // P-661, the same rule for the phrase mode: no phrase named means nothing to compare with, and
        // «everything is nought» is the one wrong answer that empties the catalogue. ColumnMap reads such
        // a profile as the flag mode; here the form says so out loud, by saving that mode.
        if ($clean['quantity_mode'] === StockSyncQuantity::Marker->value && ColumnMap::markers($markers) === []) {
            $clean['quantity_mode'] = StockSyncQuantity::Flag->value;
        }

        return $clean;
    }

    /** `sanitizeBrands()` of the legacy, including its self-repair of the old join('n') artefact. */
    public static function sanitizeBrands(mixed $brands): array
    {
        if (is_string($brands)) {
            $decoded = json_decode($brands, true);
            $brands = is_array($decoded) ? $decoded : preg_split('~[\r\n,;]+~', $brands);
        }
        if (! is_array($brands)) {
            return [];
        }
        $brands = array_values($brands);
        if (count($brands) === 1 && preg_match('~\p{Ll}n\p{Lu}~u', (string) $brands[0])) {
            $brands = preg_split('~\n+~', preg_replace('~(\p{Ll})n(\p{Lu})~u', "$1\n$2", (string) $brands[0]));
        }
        $clean = [];
        foreach ($brands as $brand) {
            $brand = trim((string) $brand);
            if ($brand !== '' && ! in_array($brand, $clean, true)) {
                $clean[] = $brand;
            }
        }

        return $clean;
    }

    /** `sanitizeAuthExtra()` of the legacy - but it keeps keys it does not know (see the class docblock). */
    public static function sanitizeAuthExtra(mixed $extra): array
    {
        if (is_string($extra)) {
            $decoded = json_decode($extra, true);
            $extra = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($extra)) {
            $extra = [];
        }
        $clean = $extra;
        $clean['login_field'] = isset($extra['login_field']) ? trim((string) $extra['login_field']) : 'login';
        $clean['password_field'] = isset($extra['password_field']) ? trim((string) $extra['password_field']) : 'password';
        $clean['link_pattern'] = isset($extra['link_pattern']) ? trim((string) $extra['link_pattern']) : '';
        if ($clean['password_field'] === '') {
            $clean['password_field'] = 'password';
        }
        foreach (['extra_fields', 'headers'] as $key) {
            $rows = [];
            if (! empty($extra[$key]) && is_array($extra[$key])) {
                foreach ($extra[$key] as $name => $value) {
                    $name = trim((string) $name);
                    if ($name !== '') {
                        $rows[$name] = (string) $value;
                    }
                }
            }
            $clean[$key] = $rows;
        }

        return $clean;
    }

    /** `sanitizeVariantRules()` of the legacy. */
    public static function sanitizeVariantRules(mixed $rules): array
    {
        if (is_string($rules)) {
            $decoded = json_decode($rules, true);
            $rules = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($rules)) {
            $rules = [];
        }
        $clean = self::defaultVariantRules();
        $clean['color_aliases'] = self::sanitizeColorAliases($rules['color_aliases'] ?? []);
        $modes = self::shortSideModes();
        if (isset($rules['short_side_mode']) && isset($modes[$rules['short_side_mode']])) {
            $clean['short_side_mode'] = $rules['short_side_mode'];
        }
        $overrides = $rules['brand_overrides'] ?? [];
        if (isset($rules['brand_overrides_text'])) {
            $overrides = self::parseBrandOverrides($rules['brand_overrides_text']);
        }
        if (is_string($overrides)) {
            $decoded = json_decode($overrides, true);
            $overrides = is_array($decoded) ? $decoded : self::parseBrandOverrides($overrides);
        }
        if (! is_array($overrides)) {
            return $clean;
        }
        foreach ($overrides as $brand => $override) {
            $brand = trim((string) $brand);
            if ($brand === '') {
                continue;
            }
            if (! is_array($override)) {
                $override = [];
            }
            $row = [
                'color_aliases' => self::sanitizeColorAliases($override['color_aliases'] ?? []),
                'short_side_mode' => $clean['short_side_mode'],
            ];
            if (isset($override['short_side_mode']) && isset($modes[$override['short_side_mode']])) {
                $row['short_side_mode'] = $override['short_side_mode'];
            }
            $clean['brand_overrides'][$brand] = $row;
        }

        return $clean;
    }

    /** The legacy's text form is one pair per line (or comma, or semicolon): `alias=color` or `alias:color`. */
    private static function sanitizeColorAliases(mixed $aliases): array
    {
        if (is_string($aliases)) {
            $text = $aliases;
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                $aliases = $decoded;
            } else {
                $aliases = [];
                foreach (preg_split('~[\r\n,;]+~u', $text) as $pair) {
                    $parts = preg_split('~\s*(?:=|:)\s*~u', trim($pair), 2);
                    if (count($parts) === 2) {
                        $aliases[$parts[0]] = $parts[1];
                    }
                }
            }
        }

        return is_array($aliases) ? self::cleanAliases($aliases) : [];
    }

    private static function cleanAliases(array $aliases): array
    {
        $clean = [];
        foreach ($aliases as $alias => $color) {
            $alias = mb_strtolower(trim((string) $alias), 'UTF-8');
            $color = strtolower(trim((string) $color));
            if ($alias !== '' && preg_match('~^[a-z][a-z0-9_]{1,31}$~', $color)) {
                $clean[$alias] = $color;
            }
        }

        return $clean;
    }

    private static function parseBrandOverrides(mixed $text): array
    {
        $out = [];
        foreach (preg_split('~[\r\n]+~u', (string) $text) as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (empty($parts[0])) {
                continue;
            }
            $out[$parts[0]] = [
                'color_aliases' => $parts[1] ?? '',
                'short_side_mode' => $parts[2] ?? self::SHORT_SIDE_SLEEPING_BAGS,
            ];
        }

        return $out;
    }

    /** The overrides as the legacy's text field shows them: `Brand | alias=color, … | mode`, one per line. */
    public static function overridesText(array $rules): string
    {
        $rows = [];
        foreach ((array) ($rules['brand_overrides'] ?? []) as $brand => $rule) {
            $aliases = implode(', ', array_map(
                fn ($alias, $color) => $alias.'='.$color,
                array_keys((array) ($rule['color_aliases'] ?? [])),
                (array) ($rule['color_aliases'] ?? []),
            ));
            $rows[] = $brand.' | '.$aliases.' | '.(($rule['short_side_mode'] ?? '') ?: self::SHORT_SIDE_SLEEPING_BAGS);
        }

        return implode("\n", $rows);
    }

    /**
     * The stored brands brought to the catalogue's own spelling, as the legacy does when it draws the form
     * (case, spaces, dashes and a "(country)" tail are ignored): "Tramp" -> "Tramp (Україна)".
     * "Зберегти" then writes the catalogue's form.
     *
     * @param  list<string>  $brands
     * @param  list<string>  $catalogue
     * @return list<string>
     */
    public static function normalizeBrands(array $brands, array $catalogue): array
    {
        $byKey = [];
        foreach ($catalogue as $brand) {
            $byKey[self::brandKey($brand)] = $brand;
        }
        $added = [];
        foreach ($brands as $brand) {
            $brand = trim((string) $brand);
            if ($brand === '') {
                continue;
            }
            $value = $byKey[self::brandKey($brand)] ?? $brand;
            if (! in_array($value, $added, true)) {
                $added[] = $value;
            }
        }

        return $added;
    }

    private static function brandKey(string $brand): string
    {
        $brand = mb_strtolower($brand, 'UTF-8');
        $brand = (string) preg_replace('~\s*\([^)]*\)~u', '', $brand);

        return (string) preg_replace('~[\s\-_.]+~u', '', $brand);
    }

    /** The record as the legacy's `decode()` hands it to the form: the columns, JSON ones as arrays. */
    private static function stored(StockSyncSupplier $record): array
    {
        $enum = fn ($value) => $value instanceof \BackedEnum ? $value->value : (string) $value;

        return [
            'code' => (string) $record->code, 'name' => (string) $record->name,
            'is_enabled' => (bool) $record->is_enabled, 'sort' => (int) $record->sort,
            'source_type' => $enum($record->source_type), 'source_path' => (string) $record->source_path,
            'source_url' => (string) $record->source_url, 'media_url' => (string) $record->media_url,
            'auth_type' => $enum($record->auth_type), 'auth_login' => (string) $record->auth_login,
            'auth_url' => (string) $record->auth_url,
            'auth_extra' => is_array($record->auth_extra) ? $record->auth_extra : [],
            'sheet_index' => (int) $record->sheet_index, 'skip_rows' => (int) $record->skip_rows,
            'column_map' => is_array($record->column_map) ? $record->column_map : [],
            'brands' => is_array($record->brands) ? $record->brands : [],
            'variant_rules' => is_array($record->variant_rules) ? $record->variant_rules : [],
            'attribute_map' => is_array($record->attribute_map) ? $record->attribute_map : [],
            'price_multiplier' => $record->price_multiplier, 'price_round' => (int) $record->price_round,
            'default_quantity' => (int) $record->default_quantity,
            'update_price' => (bool) $record->update_price, 'update_stock' => (bool) $record->update_stock,
            'zero_missing' => (bool) $record->zero_missing, 'used_update' => (bool) $record->used_update,
            'used_multiplier' => $record->used_multiplier, 'used_round' => (int) $record->used_round,
        ];
    }

    /** A column as the field shows it: the number as it is stored, '' for "no such column". */
    private static function columnMapState(array $map): array
    {
        $state = self::sanitizeColumnMap($map);
        foreach (ColumnMap::FIELDS as $field) {
            $state[$field] = $state[$field] === null ? '' : (string) $state[$field];
        }

        return $state;
    }

    /** 26.300000 -> "26.3", 1.000000 -> "1": the legacy shows a float, not the column's six decimals. */
    private static function number(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
    }
}

<?php

namespace Tests\Unit;

use App\Modules\Suppliers\Profile\SupplierProfileForm as F;
use PHPUnit\Framework\TestCase;

/**
 * docs/tasks/P-520: the legacy's `sanitize()` rules, one by one, on plain arrays (no database, no Filament). Each
 * expectation was read from `shopStocksyncSupplierPolicy` - the line is named where it is not obvious.
 */
class SupplierProfileRulesTest extends TestCase
{
    private function sanitized(array $over = []): array
    {
        return F::sanitize(array_merge(F::defaults(), $over));
    }

    public function test_the_code_is_lowered_and_cut_to_latin_digits_and_underscore_and_an_empty_name_is_the_code(): void
    {
        $p = $this->sanitized(['code' => ' Terra-Incognita_2! ', 'name' => '   ']);
        $this->assertSame('terraincognita_2', $p['code']);
        $this->assertSame('terraincognita_2', $p['name']);
        $this->assertSame('Назва', $this->sanitized(['code' => 'x', 'name' => ' Назва '])['name']);
    }

    public function test_the_numbers_are_clamped_as_in_the_legacy(): void
    {
        $p = $this->sanitized(['price_multiplier' => '32,5', 'price_round' => 9, 'sheet_index' => -3, 'skip_rows' => '-1', 'default_quantity' => -5, 'used_round' => -1, 'used_multiplier' => '0,65']);
        $this->assertSame([32.5, 4, 0, 0, 0, 0, 0.65], [$p['price_multiplier'], $p['price_round'], $p['sheet_index'], $p['skip_rows'], $p['default_quantity'], $p['used_round'], $p['used_multiplier']]);

        $zero = $this->sanitized(['price_multiplier' => 0, 'used_multiplier' => '-2']);
        $this->assertSame([1, F::DEFAULT_USED_MULTIPLIER], [$zero['price_multiplier'], $zero['used_multiplier']], 'a coefficient that is not positive falls back: 1, and 0.7 for the used');
    }

    public function test_an_unknown_source_or_entrance_falls_back_to_upload_and_none(): void
    {
        $p = $this->sanitized(['source_type' => 'ftp', 'auth_type' => 'digest']);
        $this->assertSame(['upload', 'none'], [$p['source_type'], $p['auth_type']]);
    }

    public function test_a_column_is_a_number_or_a_letter_and_no_quantity_column_means_the_constant_mode(): void
    {
        $map = F::sanitizeColumnMap(['barcode' => 'D', 'name' => '1', 'price' => 'aa', 'brand' => '', 'color' => '  ', 'size' => null, 'quantity_mode' => 'number']);
        $this->assertSame([3, 1, 26, null, null, null], [$map['barcode'], $map['name'], $map['price'], $map['brand'], $map['color'], $map['size']]);
        $this->assertSame('constant', $map['quantity_mode'], 'no quantity column: the constant mode (legacy line 603), not column 0 by accident');

        $this->assertSame('number', F::sanitizeColumnMap(['quantity' => 'C', 'quantity_mode' => 'number'])['quantity_mode']);
        $this->assertSame('flag', F::sanitizeColumnMap(['quantity' => 0, 'quantity_mode' => 'flag'])['quantity_mode']);

        // P-661: the phrase mode keeps the typing as typed, and a mode with no phrase named is saved as
        // the flag mode - «everything is nought» is the one answer that would empty a supplier's range.
        $phrases = F::sanitizeColumnMap(['quantity' => 3, 'quantity_mode' => 'marker', 'stock_markers' => ' В наявності ']);
        $this->assertSame('marker', $phrases['quantity_mode']);
        $this->assertSame('В наявності', $phrases['stock_markers'], 'kept as typed: the folding is the reader s');
        $this->assertSame('flag', F::sanitizeColumnMap(['quantity' => 3, 'quantity_mode' => 'marker'])['quantity_mode']);
        $this->assertSame('flag', F::sanitizeColumnMap(['quantity' => 3, 'quantity_mode' => 'marker', 'stock_markers' => ' , ;'])['quantity_mode']);
        $this->assertSame("є\nнемає", F::sanitizeColumnMap(['quantity' => 3, 'quantity_mode' => 'marker',
            'stock_markers' => [' є ', 'немає', '']])['stock_markers'], 'a list from hand-written JSON becomes lines');
        $this->assertSame(0, F::sanitizeColumnMap(['quantity' => '0'])['quantity'], '0 is the first column, not "no column"');
    }

    public function test_the_round_step_is_at_least_one_and_a_wrong_mode_is_the_file_mode(): void
    {
        $map = F::sanitizeColumnMap(['price_round_mode' => 'sideways', 'price_round_step' => '0', 'match' => 'x', 'match_target' => 'y']);
        $this->assertSame(['file', 1, 'barcode', 'scanbarcode'], [$map['price_round_mode'], $map['price_round_step'], $map['match'], $map['match_target']]);
        $this->assertSame(['vendor_code', 'sku'], [F::sanitizeColumnMap(['match' => 'vendor_code', 'match_target' => 'sku'])['match'], F::sanitizeColumnMap(['match' => 'vendor_code', 'match_target' => 'sku'])['match_target']]);
    }

    public function test_brands_are_trimmed_unique_and_a_text_is_split_on_lines_commas_and_semicolons(): void
    {
        $this->assertSame(['Tramp', 'Sol', 'Hey'], F::sanitizeBrands([' Tramp ', 'Sol', 'Tramp', '', 'Hey']));
        $this->assertSame(['A', 'B', 'C'], F::sanitizeBrands("A,B;\nC"));
        $this->assertSame(['A', 'B'], F::sanitizeBrands('["A","B"]'));
        $this->assertSame(['Tramp', 'Sol'], F::sanitizeBrands(['TrampnSol']), 'the old join("n") artefact repairs itself (legacy line 626)');
        $this->assertSame(['Terrain'], F::sanitizeBrands(['Terrain']), 'but an ordinary word with n inside is left alone');
    }

    public function test_brands_are_brought_to_the_catalogue_spelling_ignoring_case_spaces_dashes_and_a_country(): void
    {
        $catalogue = ['Tramp (Україна)', 'HEY-sport', 'Osprey'];
        $this->assertSame(['Tramp (Україна)', 'HEY-sport', 'Unknown'], F::normalizeBrands(['tramp', 'Hey Sport', 'Unknown', 'TRAMP'], $catalogue));
    }

    public function test_colour_synonyms_are_read_from_lines_with_equals_or_colon_and_a_bad_colour_is_dropped(): void
    {
        $rules = F::sanitizeVariantRules(['color_aliases' => "Biege = beige\nсалатовий:lime, bad=1; x=Y\nBLACK=black", 'short_side_mode' => 'weird']);
        $this->assertSame(['biege' => 'beige', 'салатовий' => 'lime', 'black' => 'black'], $rules['color_aliases'], 'the alias is lowered, the colour must be a token of 2-32 latin characters');
        $this->assertSame('sleeping_bags', $rules['short_side_mode'], 'an unknown side mode is the default one');
    }

    public function test_brand_overrides_are_read_from_a_text_and_the_text_wins_over_stored_ones(): void
    {
        $rules = F::sanitizeVariantRules([
            'short_side_mode' => 'always',
            'brand_overrides' => ['Old' => ['color_aliases' => ['a' => 'red'], 'short_side_mode' => 'never']],
            'brand_overrides_text' => "Sol | хакі=khaki | never\n | nothing\nTramp\nHey | | nonsense",
        ]);
        $this->assertSame([
            'Sol' => ['color_aliases' => ['хакі' => 'khaki'], 'short_side_mode' => 'never'],
            // The legacy's own asymmetry (parseBrandOverrides, line 559): a line with NO mode is "sleeping_bags", whatever the
            // profile says; a mode that is there but unknown inherits the profile's. Carried over as it is.
            'Tramp' => ['color_aliases' => [], 'short_side_mode' => 'sleeping_bags'],
            'Hey' => ['color_aliases' => [], 'short_side_mode' => 'always'],
        ], $rules['brand_overrides'], 'a line without a brand is skipped; the stored override is replaced by the text');
        $this->assertSame("Sol | хакі=khaki | never\nTramp |  | sleeping_bags\nHey |  | always", F::overridesText($rules));
    }

    public function test_the_three_visible_keys_are_cleaned_and_every_other_key_of_auth_extra_survives(): void
    {
        $extra = F::sanitizeAuthExtra(['login_field' => ' user ', 'password_field' => '', 'link_pattern' => ' terra-rest ', 'headers' => ['X-A' => 1, ' ' => 'dropped'], 'something_else' => ['kept' => true]]);
        $this->assertSame('user', $extra['login_field']);
        $this->assertSame('password', $extra['password_field'], 'an empty password field name is "password" (legacy line 661)');
        $this->assertSame('terra-rest', $extra['link_pattern']);
        $this->assertSame(['X-A' => '1'], $extra['headers']);
        $this->assertSame(['kept' => true], $extra['something_else']);

        $this->assertSame('', F::sanitizeAuthExtra(['login_field' => ''])['login_field'], 'an empty login field means "no login is sent" and must stay empty');
        $this->assertSame('login', F::sanitizeAuthExtra([])['login_field']);
    }

    public function test_the_password_is_in_the_answer_only_when_one_was_typed(): void
    {
        $this->assertArrayNotHasKey('auth_password', F::attributes(['code' => 'x', 'new_password' => '']));
        $this->assertArrayNotHasKey('auth_password', F::attributes(['code' => 'x', 'new_password' => null]));
        $this->assertSame('not-a-real-password', F::attributes(['code' => 'x', 'new_password' => 'not-a-real-password'])['auth_password']);
    }

    public function test_the_form_state_is_built_by_name_and_names_no_password(): void
    {
        $state = F::state(null);
        $this->assertArrayNotHasKey('auth_password', $state);
        $this->assertArrayNotHasKey('new_password', $state);
        $this->assertSame(['login_field', 'password_field', 'link_pattern'], array_keys($state['auth_extra']));
    }
}

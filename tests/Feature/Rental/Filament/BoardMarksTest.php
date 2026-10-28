<?php

namespace Tests\Feature\Rental\Filament;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Enums\BoardMarkKind;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\BoardMarksAreFixed;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Resources\BoardMarks\BoardMarkResource;
use App\Modules\Rental\Filament\Resources\BoardMarks\Pages\EditBoardMark;
use App\Modules\Rental\Filament\Resources\BoardMarks\Pages\ListBoardMarks;
use App\Modules\Rental\Fleet\BoardMarks;
use App\Modules\Rental\Fleet\Sheet\SheetBookingStripsReader;
use App\Modules\Rental\Models\BoardMark;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Filament\Actions\DeleteAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * docs/tasks/P-178-board-marks-are-editable.md: the letters of the occupancy board and the words of
 * its legend are data the owner edits. The main test puts four letters that exist nowhere in the
 * code on the board and requires that every mark the page draws is one of them: a letter left in
 * the template would be a mark outside that set, and the test goes red.
 */
class BoardMarksTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    /** Not Cyrillic letters the old board used and not words the old legend had. */
    private const NEW = ['start' => 'Ж1', 'end' => 'Ж2', 'verbal' => 'Ж3', 'pinned' => 'Ж4'];

    private const OLD_MARKS = ['З', 'С', 'УБ', 'П'];

    private Location $location;

    private int $orderId;

    private User $manager;

    private CatalogueProduct $tent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function booking(string $from, string $to, BookingStatus $status = BookingStatus::Paid): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function unit(string $no): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no, 'size' => null,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function issue(RentalBooking $booking, FleetUnit $unit): void
    {
        Occupancy::create([
            'catalogue_product_id' => $unit->catalogue_product_id, 'fleet_unit_id' => $unit->id,
            'location_id' => $this->location->id, 'cause' => OccupancyCause::Booking, 'booking_id' => $booking->id,
            'planned_from' => $booking->date_from, 'planned_to' => $booking->date_to, 'actual_from' => now(),
        ]);
    }

    /** One of everything the board marks: start and end, a one-day verbal (all three at once), a pin, a verbal in the lane. */
    private function scenario(): void
    {
        $this->issue($this->booking('2026-10-05', '2026-10-07'), $this->unit('T-1'));
        $this->issue($this->booking('2026-10-10', '2026-10-10', BookingStatus::Verbal), $this->unit('T-2'));
        app(PinUnit::class)($this->booking('2026-10-12', '2026-10-13'), $this->unit('T-3'), $this->manager);
        $this->booking('2026-10-15', '2026-10-16', BookingStatus::Verbal);
    }

    private function boardHtml(): string
    {
        $this->manager->forceFill(['board_notes_open' => true])->save();

        return $this->get(OccupancyBoard::getUrl(['month' => '2026-10']))->assertOk()->getContent();
    }

    /** @return list<string> the text of every mark span on the page */
    private function markTexts(string $html): array
    {
        preg_match_all('/<span class="occ-mark"[^>]*>(.*?)<\/span>/su', $html, $m);

        return array_map(fn ($t) => trim(html_entity_decode($t, ENT_QUOTES)), $m[1]);
    }

    private function setMarks(array $marks, array $meanings = []): void
    {
        foreach ($marks as $code => $mark) {
            BoardMark::where('code', $code)->sole()->update(['mark' => $mark] + (isset($meanings[$code]) ? ['name_uk' => $meanings[$code]] : []));
        }
    }

    public function test_the_four_rows_come_with_the_letters_and_words_the_board_already_showed(): void
    {
        $rows = BoardMark::orderBy('id')->get(['code', 'mark', 'name_uk', 'name_ru'])->map->getAttributes()->all();
        $this->assertSame([
            ['code' => 'start', 'mark' => 'З', 'name_uk' => 'видано (перший день броні)', 'name_ru' => 'выдано (первый день брони)'],
            ['code' => 'end', 'mark' => 'С', 'name_uk' => 'здано (останній день броні)', 'name_ru' => 'сдано (последний день брони)'],
            ['code' => 'verbal', 'mark' => 'УБ', 'name_uk' => 'усна бронь', 'name_ru' => 'устная бронь'],
            ['code' => 'pinned', 'mark' => 'П', 'name_uk' => 'річ закріплено за бронню, але ще не видано (пунктирна рамка)', 'name_ru' => 'вещь закреплена за бронью, но ещё не выдана (пунктирная рамка)'],
        ], $rows);
        $this->assertSame(['start', 'end', 'verbal', 'pinned'], array_map(fn (BoardMarkKind $k) => $k->value, BoardMarkKind::cases()));
    }

    public function test_the_untouched_board_draws_the_old_letters_in_legend_cells_lane_and_note(): void
    {
        $this->scenario();
        $html = $this->boardHtml();

        $texts = $this->markTexts($html);
        // legend 4 + cells: start (T-1 5th, T-2 10th) 2, pin 1, end (T-1 7th, T-2 10th, T-3 13th) 3, verbal T-2 + lane 2 days = 1 + 2
        $this->assertSame(['З' => 3, 'С' => 4, 'УБ' => 4, 'П' => 2], array_count_values($texts));
        $this->assertStringContainsString('з позначкою П)', $html);
    }

    public function test_changed_marks_show_in_the_legend_the_cells_the_lane_and_the_note_and_the_old_ones_nowhere(): void
    {
        $this->scenario();
        $this->actingAs($this->manager);
        $this->setMarks(self::NEW, ['start' => 'ЖОВТЕНЬ-ПОЧАТОК', 'pinned' => 'ЖОВТЕНЬ-ПІН']);

        $html = $this->boardHtml();
        $texts = $this->markTexts($html);

        $this->assertSame([], array_values(array_diff($texts, array_values(self::NEW))), 'every mark the page draws is one of the four edited ones');
        $this->assertSame(['Ж1' => 3, 'Ж2' => 4, 'Ж3' => 4, 'Ж4' => 2], array_count_values($texts), 'legend (one each) + cells + lane');
        foreach (self::OLD_MARKS as $old) {
            $this->assertNotContains($old, $texts);
        }
        $this->assertStringContainsString('ЖОВТЕНЬ-ПОЧАТОК', $html, 'the legend words are edited too');
        $this->assertStringContainsString('ЖОВТЕНЬ-ПІН', $html);
        $this->assertStringNotContainsString('перший день броні', $html);
        $this->assertStringNotContainsString('з позначкою П', $html, 'the note names the pin by its edited letter');
        $this->assertStringContainsString('з позначкою Ж4', $html);
    }

    public function test_the_template_writes_no_mark_of_its_own(): void
    {
        $source = file_get_contents(resource_path('views/filament/rental/fleet/occupancy-board.blade.php'));
        foreach (self::OLD_MARKS as $old) {
            $this->assertDoesNotMatchRegularExpression('/>\s*'.$old.'\s*</u', $source, "the letter {$old} between tags");
        }
        $this->assertStringNotContainsString('з позначкою П', $source);
    }

    public function test_a_russian_interface_shows_the_russian_words_and_an_empty_one_falls_back_to_ukrainian(): void
    {
        $this->assertSame('видано (перший день броні)', app(BoardMarks::class)->meaning(BoardMarkKind::Start));
        app()->setLocale('ru');
        $this->assertSame('выдано (первый день брони)', app(BoardMarks::class)->meaning(BoardMarkKind::Start));
        BoardMark::where('code', 'start')->update(['name_ru' => null]);
        app(BoardMarks::class)->forget();
        $this->assertSame('видано (перший день броні)', app(BoardMarks::class)->meaning(BoardMarkKind::Start));
        $this->assertSame('З', app(BoardMarks::class)->mark(BoardMarkKind::Start));
    }

    public function test_a_letter_and_its_legend_words_change_over_real_http(): void
    {
        $label = BoardMark::where('code', 'verbal')->sole();
        $html = $this->get(BoardMarkResource::getUrl('edit', ['record' => $label]))->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        $snapshot = null;
        foreach ($m[1] as $raw) {
            $candidate = html_entity_decode($raw, ENT_QUOTES);
            if (str_ends_with(json_decode($candidate, true)['memo']['name'], 'EditBoardMark')) {
                $snapshot = $candidate;
            }
        }
        $this->assertNotNull($snapshot);

        $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => ['data.mark' => 'НБ', 'data.name_uk' => 'неоплачена бронь'],
            'calls' => [['path' => '', 'method' => 'save', 'params' => []]],
        ]]])->assertOk();

        $this->assertSame('НБ', $label->fresh()->mark);
        $this->scenario();
        $board = $this->boardHtml();
        $this->assertContains('НБ', $this->markTexts($board));
        $this->assertStringContainsString('неоплачена бронь', $board);
        $this->assertNotContains('УБ', $this->markTexts($board));
    }

    public function test_the_legend_words_are_editable_on_their_own(): void
    {
        $label = BoardMark::where('code', 'end')->sole();
        Livewire::test(EditBoardMark::class, ['record' => $label->getKey()])
            ->fillForm(['name_uk' => 'повернуто', 'name_ru' => 'возвращено'])
            ->call('save')
            ->assertHasNoFormErrors();

        $label->refresh();
        $this->assertSame(['С', 'повернуто', 'возвращено'], [$label->mark, $label->name_uk, $label->name_ru]);
    }

    public function test_an_empty_letter_is_not_saved(): void
    {
        $label = BoardMark::where('code', 'start')->sole();
        foreach (['', '   '] as $blank) {
            Livewire::test(EditBoardMark::class, ['record' => $label->getKey()])
                ->fillForm(['mark' => $blank])
                ->call('save')
                ->assertHasFormErrors(['mark']);
        }
        $this->assertSame('З', $label->fresh()->mark);
    }

    public function test_a_letter_with_a_space_in_it_is_not_saved(): void
    {
        $label = BoardMark::where('code', 'start')->sole();
        Livewire::test(EditBoardMark::class, ['record' => $label->getKey()])
            ->fillForm(['mark' => 'А Б'])
            ->call('save')
            ->assertHasFormErrors(['mark' => 'regex']);
        $this->assertSame('З', $label->fresh()->mark);
    }

    public function test_two_equal_letters_are_not_saved_and_the_row_may_keep_its_own(): void
    {
        $start = BoardMark::where('code', 'start')->sole();

        foreach (['С', 'с', 'УБ'] as $taken) {
            Livewire::test(EditBoardMark::class, ['record' => $start->getKey()])
                ->fillForm(['mark' => $taken])
                ->call('save')
                ->assertHasFormErrors(['mark' => 'unique']);
        }
        $this->assertSame('З', $start->fresh()->mark);

        Livewire::test(EditBoardMark::class, ['record' => $start->getKey()])
            ->fillForm(['mark' => 'З', 'name_uk' => 'видано'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('видано', $start->fresh()->name_uk);
    }

    public function test_the_database_itself_refuses_two_equal_letters(): void
    {
        $this->expectException(QueryException::class);
        DB::table('board_marks')->where('code', 'start')->update(['mark' => 'С']);
    }

    public function test_the_longest_letter_is_three_characters(): void
    {
        $this->assertSame(3, BoardMark::MAX_LENGTH);
        $this->assertSame(3, (int) DB::selectOne("select character_maximum_length as n from information_schema.columns where table_schema = database() and table_name = 'board_marks' and column_name = 'mark'")->n);

        $label = BoardMark::where('code', 'start')->sole();
        Livewire::test(EditBoardMark::class, ['record' => $label->getKey()])
            ->fillForm(['mark' => 'АБВГ'])
            ->call('save')
            ->assertHasFormErrors(['mark' => 'max']);
        $this->assertSame('З', $label->fresh()->mark);

        Livewire::test(EditBoardMark::class, ['record' => $label->getKey()])
            ->fillForm(['mark' => 'АБВ'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('АБВ', $label->fresh()->mark);
    }

    public function test_rows_can_be_neither_created_nor_deleted_nor_recoded(): void
    {
        $this->assertFalse(BoardMarkResource::canCreate());
        $this->assertFalse(BoardMarkResource::canDeleteAny());
        $this->assertFalse(BoardMarkResource::canDelete(BoardMark::first()));
        $this->assertArrayNotHasKey('create', BoardMarkResource::getPages());

        $this->get(BoardMarkResource::getUrl('index').'/create')->assertNotFound();

        Livewire::test(ListBoardMarks::class)->assertTableActionDoesNotExist(DeleteAction::class)->assertCountTableRecords(4);

        $this->expectedFixed(fn () => BoardMark::create(['mark' => 'Ю']));
        $this->expectedFixed(fn () => BoardMark::first()->delete());
        $this->expectedFixed(function () {
            $row = BoardMark::first();
            $row->code = 'other';
            $row->save();
        });
        $this->assertSame(4, BoardMark::count());
        $this->assertSame(['start', 'end', 'verbal', 'pinned'], BoardMark::orderBy('id')->pluck('code')->all());
    }

    private function expectedFixed(callable $do): void
    {
        try {
            $do();
            $this->fail('the fixed set was changed');
        } catch (BoardMarksAreFixed $e) {
            $this->assertSame(BoardMarksAreFixed::MESSAGE, $e->getMessage());
        }
    }

    public function test_only_the_full_access_role_opens_the_screen_over_http(): void
    {
        $label = BoardMark::first();
        foreach ([BoardMarkResource::getUrl('index'), BoardMarkResource::getUrl('edit', ['record' => $label])] as $url) {
            $this->get($url)->assertOk();
        }

        foreach ([User::factory()->create(), User::factory()->staff()->create(), User::factory()->staff()->create(['role' => UserRole::CatalogueOnly])] as $other) {
            $this->actingAs($other);
            $this->get(BoardMarkResource::getUrl('index'))->assertForbidden();
            $this->get(BoardMarkResource::getUrl('edit', ['record' => $label]))->assertForbidden();
        }
    }

    public function test_the_sheet_reader_codes_are_the_sheet_owners_and_do_not_follow_the_board(): void
    {
        $codes = ['УБ' => 1, 'ОБ' => 2, 'З' => 3, 'НП' => 3, 'С' => 0];
        $this->assertSame($codes, SheetBookingStripsReader::CODES);

        $this->setMarks(self::NEW);
        $this->assertSame($codes, SheetBookingStripsReader::CODES, 'a board letter changed, the file letters did not');

        $source = file_get_contents((new \ReflectionClass(SheetBookingStripsReader::class))->getFileName());
        $this->assertStringNotContainsString('BoardMark', $source, 'the reader does not read the board marks');
        $this->assertSame('f3f0b4cd18339b06d2c24b618420e4ce', md5($source));
    }

    public function test_a_second_screen_reads_a_mark_with_one_call(): void
    {
        $this->setMarks(['pinned' => 'Ж4'], ['pinned' => 'закріплено']);
        $this->assertSame('Ж4', app(BoardMarks::class)->mark(BoardMarkKind::Pinned));
        $this->assertSame('закріплено', app(BoardMarks::class)->meaning(BoardMarkKind::Pinned));
    }

    /** Queries of one board request measured 2026-10-09 before the marks moved into the table, with and without marked cells. */
    private const QUERIES_BEFORE = 9;

    private function queriesOnBoard(): int
    {
        $this->get(OccupancyBoard::getUrl(['month' => '2026-10']))->assertOk();
        app(BoardMarks::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(OccupancyBoard::getUrl(['month' => '2026-10']))->assertOk();
        $n = count(DB::getQueryLog());
        $this->assertSame(1, collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'board_marks'))->count(), 'the four rows are read once');
        DB::disableQueryLog();

        return $n;
    }

    public function test_the_marks_cost_one_query_however_many_cells_draw_them(): void
    {
        $few = $this->queriesOnBoard();
        $this->scenario();
        $many = $this->queriesOnBoard();

        $this->assertSame(self::QUERIES_BEFORE + 1, $few, 'nine before; the one new query reads the four rows');
        $this->assertSame($few, $many, 'seven marked cells and the lane cost the same as none');
    }
}

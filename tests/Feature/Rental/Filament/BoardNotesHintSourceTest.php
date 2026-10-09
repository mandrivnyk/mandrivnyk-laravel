<?php

namespace Tests\Feature\Rental\Filament;

use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use Tests\TestCase;

/**
 * P-170: the folded line of the occupancy board quotes the last sentence of
 * OccupancyBoard::NOT_SHOWN. The sentence has one source, the constant NOT_SHOWN_HINT, which
 * NOT_SHOWN ends with and the blade reads. No hash: a legitimate change of the words moves both
 * readers together and breaks nothing here; a literal copy in the blade is what fails.
 */
class BoardNotesHintSourceTest extends TestCase
{
    private function boardView(): string
    {
        return file_get_contents(resource_path('views/filament/rental/fleet/occupancy-board.blade.php'));
    }

    public function test_the_long_text_ends_with_the_hint(): void
    {
        $this->assertStringEndsWith(OccupancyBoard::NOT_SHOWN_HINT, OccupancyBoard::NOT_SHOWN);
    }

    public function test_the_blade_does_not_carry_the_sentence_as_a_literal(): void
    {
        $this->assertStringNotContainsString(OccupancyBoard::NOT_SHOWN_HINT, $this->boardView());
        $this->assertStringContainsString('B::NOT_SHOWN_HINT', $this->boardView());
    }

    public function test_the_blade_has_no_literal_tail_of_the_long_text_either(): void
    {
        $tail = mb_substr(OccupancyBoard::NOT_SHOWN, -30);
        $this->assertStringNotContainsString($tail, $this->boardView());
    }
}

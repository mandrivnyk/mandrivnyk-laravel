<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Modules\Rental\Catalogue\AttributeDictionary;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/**
 * docs/tasks/P-301-the-dictionary-of-attributes-has-no-screen.md, ADR 0022, ADR 0029: the dictionary of the
 * characteristics, READ-ONLY. One screen, two looks at the same rows: the list of the characteristics and the types
 * with their characteristics. The characteristics come from the legacy by the import; here they are only seen, so the
 * page has no form, no action and no write (a test compares the tables before and after).
 *
 * Access is the catalogue's own (any staff user, like RentalCatalogue): the catalogue holds no power of its own yet
 * (PowerLayout), and nothing here is money, a client or an order.
 *
 * The page keeps the choice of the look in the address (`?look=types`), so the link can be sent and a reload stays.
 * The sums and the rows come from {@see AttributeDictionary}, which is this screen's own helper.
 */
class CatalogueAttributesScreen extends Page
{
    public const LOOK_LIST = 'list';

    public const LOOK_TYPES = 'types';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Характеристики');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Характеристики товарів');
    }

    protected static ?string $slug = 'catalogue-attributes';

    /** Right after the catalogue (which has no number, so 0 by Filament's own order). */
    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.rental.catalogue.attributes';

    #[Url(as: 'look', except: self::LOOK_LIST)]
    public string $look = self::LOOK_LIST;

    public function show(string $look): void
    {
        $this->look = in_array($look, [self::LOOK_LIST, self::LOOK_TYPES], true) ? $look : self::LOOK_LIST;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        // Both are read whatever the look: the summary line above the switch counts both (158 characteristics, 24 types).
        $types = AttributeDictionary::types();
        $attributes = AttributeDictionary::attributes();

        return [
            'look' => $this->look === self::LOOK_TYPES ? self::LOOK_TYPES : self::LOOK_LIST,
            'characteristics' => $attributes,
            'types' => $types,
            'snapshotAt' => AttributeDictionary::snapshotAt(),
        ];
    }
}

<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Modules\Rental\Enums\FleetUnitStatus;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * docs/tasks/P-147-how-rental-works.md: the order of work for a content manager and a
 * manager, written down once. A page of text: no model, no form, nothing it writes.
 *
 * The rule of the page is "only what the screens have today". Every button it names was
 * looked up in the code when it was written (the list is in the report of P-147), and what
 * does not exist yet is said in the last section, not left out. The unit statuses in the
 * text come from {@see FleetUnitStatus}, not from memory: a case added there without a word
 * here fails `HowRentalWorksTest`.
 *
 * Access is the panel's own (any staff user), the default of a Filament page: the text holds
 * no client or order data, and it is read by the content manager (who has no orders) as much
 * as by the manager.
 */
class HowRentalWorks extends Page
{
    protected string $view = 'filament.rental.how-rental-works';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Як працює прокат');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Як працює прокат');
    }

    protected static ?string $slug = 'how-rental-works';

    /**
     * Right before "Розробка", in a group of its own: the group "Проєкт" is by P-81 the owner's
     * alone and last, with one entry, and a manager's page does not belong in it.
     */
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('Інструкція');
    }

    protected static ?int $navigationSort = 999;

    /** The seven headings, in order; the test reads them from the rendered page. */
    public const SECTIONS = [
        'two-things' => 'Дві речі, які легко сплутати',
        'new-product' => 'Контент-менеджер: новий товар',
        'new-fleet' => 'Контент-менеджер: новий парк',
        'phone-call' => 'Менеджер: дзвонить клієнт',
        'issue' => 'Менеджер: видача',
        'receive' => 'Менеджер: приймання',
        'not-yet' => 'Чого ще немає',
    ];

    /**
     * Words for the results of an inspection that bring a unit back or keep it out, read from
     * FleetUnitStatus::label() (P-191), the same words the screen's select shows. `written_off` is not an
     * inspection result in the text: a unit leaves by the "Списати" button.
     *
     * @return array<string, string> code => word
     */
    public static function inspectionResults(): array
    {
        return collect([FleetUnitStatus::Ready, FleetUnitStatus::Cleaning, FleetUnitStatus::Recompleting, FleetUnitStatus::Repair])
            ->mapWithKeys(fn (FleetUnitStatus $s) => [$s->value => $s->label()])
            ->all();
    }

    public function getSubheading(): ?string
    {
        return __('Порядок дій, не підстави рішень. Описано лише те, що є на екранах сьогодні.');
    }
}

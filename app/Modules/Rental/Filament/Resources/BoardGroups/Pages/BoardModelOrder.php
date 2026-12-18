<?php

namespace App\Modules\Rental\Filament\Resources\BoardGroups\Pages;

use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Support\LocalizedName;
use Filament\Resources\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * P-111 (docs/tasks/P-111-drag-to-reorder.md): where the owner places the models inside one tab of the
 * occupancy board, by dragging. The drag writes `catalogue_products.board_sort` = 1..N for the models of
 * that tab in one UPDATE (Filament's own reorder handler); nothing here is typed and no category, group or
 * name is touched. A model nobody placed shows "за назвою" and goes after the placed ones on the board.
 * The list is the models the board can show: with units, with an entered capacity, or with a booking.
 * Dragging only reaches the models of the open tab (the query scopes the UPDATE), so a model of another
 * tab in the request is ignored.
 */
class BoardModelOrder extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = BoardGroupResource::class;

    protected string $view = 'filament.rental.fleet.board-model-order';

    public function getTitle(): string|Htmlable
    {
        return __('Порядок моделей на дошці');
    }

    /** A group id or `other`; empty or unknown means the first tab. */
    #[Url(as: 'tab', except: '')]
    public string $tab = '';

    public function getSubheading(): ?string
    {
        return __('Перетягніть модель туди, де їй місце у вкладці. Моделі без місця стоять після розставлених, за назвою.');
    }

    /** @var array<string, string>|null */
    private ?array $options = null;

    /** @return array<string, string> */
    public function tabOptions(): array
    {
        return $this->options ??= BoardGroupResource::tabOptions();
    }

    public function openTab(): string
    {
        $options = $this->tabOptions();

        return array_key_exists($this->tab, $options) ? $this->tab : (string) array_key_first($options);
    }

    private function name(string $column): string
    {
        return "(select name from catalogue_product_translations t where t.catalogue_product_id = catalogue_products.id and t.locale = '{$column}' limit 1)";
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => BoardGroupResource::scopeToTab(
                CatalogueProduct::query()->where(fn (Builder $q) => $q
                    ->whereIn('id', DB::table('fleet_units')->select('catalogue_product_id'))
                    ->orWhereNotNull('fleet_capacity')
                    ->orWhereIn('id', DB::table('rental_bookings')->select('catalogue_product_id')->whereNotNull('catalogue_product_id')->where('status', '!=', 'cancelled'))),
                $this->openTab(),
            )->with('translations'))
            ->reorderable('board_sort')
            ->defaultSort(fn (Builder $query) => $query
                ->orderByRaw('board_sort is null')->orderBy('board_sort')
                // P-670: the same order as the words above - Ukrainian first. A list whose labels read
                // uk and whose rows are sorted by ru looks unsorted to the person reading it.
                ->orderByRaw('lower(coalesce('.$this->name('uk').', '.$this->name('ru').', slug))')->orderBy('id'))
            ->paginated(false)
            ->columns([
                TextColumn::make('label')->label(fn () => __('Модель'))
                    ->state(fn (CatalogueProduct $r) => $r->short_name ?? LocalizedName::of($r->translations) ?? $r->slug)
                    ->description(fn (CatalogueProduct $r) => $r->short_name === null ? null : (LocalizedName::of($r->translations) ?? $r->slug)),
                TextColumn::make('board_sort')->label(fn () => __('Місце'))->placeholder(__('за назвою')),
            ]);
    }
}

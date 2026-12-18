<?php

namespace App\Modules\Rental\Filament\Resources\Deposits;

use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Deposit\DepositSets;
use App\Modules\Rental\Deposit\DepositWords;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Filament\DepositActions;
use App\Modules\Rental\Filament\Resources\Deposits\Pages\ListDeposits;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\ShopTime;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-168-deposit-is-never-taken.md, ADR 0015: the list of deposits, by default the
 * ones still on hand, oldest first. A deposit is taken from the order's card and closed here or
 * there; the list creates and deletes nothing. Sums are whole hryvnias.
 */
class DepositResource extends SentenceCaseResource
{
    protected static ?string $model = Deposit::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Застави');
    }

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('застава');
    }

    public static function getPluralModelLabel(): string
    {
        return __('застави');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['order.customer', 'order.deposits', 'heldBy', 'returnedBy', 'withheldFleetUnit']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('held_at', 'asc')
            ->defaultPaginationPageOption(50)
            ->filters([
                SelectFilter::make('status')
                    ->label(fn () => __('Стан'))
                    ->options(collect(DepositStatus::cases())->mapWithKeys(fn (DepositStatus $s): array => [$s->value => DepositWords::status($s)])->all())
                    ->default(DepositStatus::Held->value),
            ])
            ->columns([
                TextColumn::make('order.number')
                    ->label(fn () => __('Замовлення'))
                    ->state(fn (Deposit $record): string => OrderNumber::format($record->order?->number) ?? __(OrderCardPresenter::NUMBER_NONE))
                    ->url(fn (Deposit $record): string => OrderResource::getUrl('view', ['record' => $record->order_id])),
                TextColumn::make('order.customer.name')->label(fn () => __('Клієнт'))->placeholder('—')->toggleable(),
                TextColumn::make('kind')->label(fn () => __('Що на руках'))->state(fn (Deposit $record): string => DepositWords::what($record))
                    // P-270: money and a document taken together are one deposit of two rows; the list says so beside each.
                    ->description(fn (Deposit $record): ?string => ($p = DepositSets::partners($record->order?->deposits ?? collect())[$record->id] ?? null) === null ? null : __('одна застава разом із: :what', ['what' => DepositWords::what($p)]))
                    ->toggleable(),
                TextColumn::make('status')->label(fn () => __('Стан'))->badge()
                    ->state(fn (Deposit $record): string => DepositWords::status($record->status))->toggleable(),
                TextColumn::make('held_at')->label(fn () => __('Взято'))->dateTime('d.m.y H:i')->timezone(ShopTime::zone())->sortable()->toggleable(),
                TextColumn::make('heldBy.name')->label(fn () => __('Хто взяв'))->placeholder('—')->toggleable(),
                TextColumn::make('outcome')->label(fn () => __('Чим закрито'))
                    ->state(fn (Deposit $record): ?string => DepositWords::outcome($record))
                    ->description(fn (Deposit $record): ?string => $record->withheld_reason === null ? null : $record->withheld_reason.' ('.$record->withheldFleetUnit?->inventory_no.')')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->recordActions([
                DepositActions::return(fn () => null)
                    ->visible(fn (Deposit $record): bool => $record->status === DepositStatus::Held),
                DepositActions::withhold(fn () => null)
                    ->visible(fn (Deposit $record): bool => $record->status === DepositStatus::Held && $record->kind !== DepositKind::Document),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListDeposits::route('/')];
    }
}

<?php

namespace App\Modules\Orders\Filament;

use App\Modules\Orders\Actions\CustomDeposit;
use App\Modules\Orders\Models\Order;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;

/**
 * docs/tasks/P-149-deposit-rules.md: the deposit block of the order form, shared
 * by the create page and the edit page.
 *
 * The create form shows today's rule on the lines as typed; the edit form (P-152)
 * shows the deposit written in the order for the lines still as saved, and
 * today's rule only for new and changed lines. Nothing is filled in from the sums. The individual deposit is two fields a person fills in
 * by hand, a figure and a text, and both are required once the switch is on.
 */
final class OrderFormDeposit
{
    public static function section(bool $edit, ?\Closure $exceptOrderId = null): Section
    {
        return Section::make(__('Застава'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
            View::make('filament.orders.create-deposit')->viewData(fn (Get $get): array => [
                'deposit' => OrderDepositPresenter::preview(
                    OrderFormPresenter::depositLines(OrderFormDates::linesOf($get), $exceptOrderId ? $exceptOrderId() : null),
                    $exceptOrderId ? $exceptOrderId() : null,
                ),
                'edit' => $edit,
            ]),
            Toggle::make('deposit_custom')
                ->label(fn () => __('Індивідуальна застава'))
                ->helperText(__('Відступ від правила: інша сума, інший документ чи кілька. Сума й текст вводяться вручну і лишаються в замовленні.'))
                ->default(false)
                ->live(),
            TextInput::make('deposit_custom_amount')
                ->label(fn () => __('Сума індивідуальної застави, грн'))
                ->numeric()
                ->minValue(0)
                ->step(0.01)
                ->visible(fn (Get $get): bool => (bool) $get('deposit_custom'))
                ->required(fn (Get $get): bool => (bool) $get('deposit_custom')),
            Textarea::make('deposit_custom_note')
                ->label(fn () => __('Що погоджено'))
                ->rows(3)
                ->maxLength(CustomDeposit::NOTE_MAX)
                ->helperText(__('Наприклад: «тільки паспорт, без грошей» або «2000 грн і права».'))
                ->visible(fn (Get $get): bool => (bool) $get('deposit_custom'))
                ->required(fn (Get $get): bool => (bool) $get('deposit_custom')),
        ]);
    }

    /** @param  array<string, mixed>  $data  the saved form state */
    public static function customOf(array $data): ?CustomDeposit
    {
        return empty($data['deposit_custom'])
            ? null
            : new CustomDeposit($data['deposit_custom_amount'] ?? null, $data['deposit_custom_note'] ?? null);
    }

    /** @return array<string, mixed> */
    public static function fillFor(Order $order): array
    {
        return [
            'deposit_custom' => $order->deposit_custom_note !== null,
            'deposit_custom_amount' => $order->deposit_custom_amount === null ? null : (float) $order->deposit_custom_amount,
            'deposit_custom_note' => $order->deposit_custom_note,
        ];
    }
}

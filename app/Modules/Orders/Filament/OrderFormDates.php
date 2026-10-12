<?php

namespace App\Modules\Orders\Filament;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * docs/tasks/P-148-order-lines-dates.md: the dates of an order form.
 *
 * A booking keeps its own `date_from`/`date_to` (one per line, nothing about
 * that changes), but a manager types one pair for the whole order. The pair
 * lives in the form only (`shared_from`, `shared_to`); on the way to the
 * operation {@see self::expand()} writes it into every line, so
 * `CreateOrder`/`EditOrder` still get lines with their own dates, exactly as
 * before. With the switch `individual_dates` on, the lines carry their own.
 *
 * Shared by the create page ({@see \App\Modules\Orders\Filament\Resources\Orders\OrderResource})
 * and the edit page, so both read the dates one way.
 */
final class OrderFormDates
{
    /**
     * The date fields of this panel are the browser's own `<input type="date">`
     * (Filament's default), and Chrome opens its calendar only from the little
     * icon at the right edge. `showPicker()` opens it from a click anywhere on
     * the field.
     *
     * P-154: this must be an Alpine *expression* or an `if (...)` statement.
     * Alpine compiles an `x-on` value as `__self.result = <value>` unless it
     * starts with `if (`/`let`/`const`, so the first version, `try { ... } catch
     * (e) {}`, was a SyntaxError at compile time: the handler never existed, and
     * the `catch` never ran (it could not have caught a compile error anyway).
     * Checked in node against Alpine's own wrapper: the old value fails with
     * "Unexpected token 'try'", this one compiles.
     *
     * A browser without `showPicker` is left alone (icon only, no error). Anything
     * else that `showPicker()` throws is not swallowed: Alpine reports it in the
     * console, which is where a handler on the wrong element would show up.
     */
    public const OPEN_ON_CLICK = "if (typeof \$el.showPicker === 'function') { \$el.showPicker() }";

    /** @return array<int, \Filament\Schemas\Components\Component> the shared pair and the switch, above the lines */
    public static function sharedFields(bool $todayByDefault): array
    {
        return [
            self::picker('shared_from', 'Видача')
                ->default($todayByDefault ? fn (): string => \App\Modules\Rental\ShopTime::dateString() : null)
                ->live()
                ->visible(fn (Get $get): bool => ! $get('individual_dates'))
                ->required(fn (Get $get): bool => ! $get('individual_dates')),
            self::picker('shared_to', 'Повернення')
                ->live()
                ->visible(fn (Get $get): bool => ! $get('individual_dates'))
                ->required(fn (Get $get): bool => ! $get('individual_dates'))
                ->afterOrEqual('shared_from'),
            Toggle::make('individual_dates')
                ->label('Різні строки для позицій')
                ->helperText('Типово всі позиції беруть спільні дати. Увімкніть, коли позиції на різні дати.')
                ->default(false)
                ->live()
                ->afterStateUpdated(fn (bool $state, Get $get, Set $set) => self::switched($state, $get, $set))
                ->columnSpanFull(),
        ];
    }

    /** The pair on one line: shown only when the lines carry their own dates. */
    public static function lineFields(): array
    {
        return [
            self::picker('date_from', 'Видача')
                ->default(fn (Get $get): ?string => self::firstLine($get)['date_from'] ?? null)
                ->live()
                ->visible(fn (Get $get): bool => (bool) $get('../../individual_dates'))
                ->required(fn (Get $get): bool => (bool) $get('../../individual_dates'))
                ->columnSpan(['sm' => 2]),
            self::picker('date_to', 'Повернення')
                ->default(fn (Get $get): ?string => self::firstLine($get)['date_to'] ?? null)
                ->live()
                ->visible(fn (Get $get): bool => (bool) $get('../../individual_dates'))
                ->required(fn (Get $get): bool => (bool) $get('../../individual_dates'))
                ->afterOrEqual('date_from')
                ->columnSpan(['sm' => 2]),
        ];
    }

    private static function picker(string $name, string $label): DatePicker
    {
        return DatePicker::make($name)->label($label)->extraInputAttributes(['x-on:click' => self::OPEN_ON_CLICK]);
    }

    /**
     * What a new line starts with: the dates of the first line, so the common
     * action is "the same as before". Only while lines carry their own dates;
     * with shared dates the line has none of its own to default.
     *
     * @return array{date_from?: ?string, date_to?: ?string}
     */
    private static function firstLine(Get $get): array
    {
        if (! $get('../../individual_dates')) {
            return [];
        }

        $first = collect($get('../../items') ?? [])->first(fn ($line) => is_array($line));

        return is_array($first) ? ['date_from' => $first['date_from'] ?? null, 'date_to' => $first['date_to'] ?? null] : [];
    }

    /**
     * The switch moved. On: every line starts from the shared pair (typed dates
     * are not dropped). Off: only when the lines still agree; if they have
     * drifted apart the switch goes back on and the manager is told which pairs
     * there are — folding them into one pair would erase all but one.
     */
    private static function switched(bool $on, Get $get, Set $set): void
    {
        $items = $get('items') ?? [];

        if ($on) {
            foreach ($items as $key => $item) {
                $items[$key]['date_from'] = $get('shared_from');
                $items[$key]['date_to'] = $get('shared_to');
            }
            $set('items', $items);

            return;
        }

        $pairs = self::pairs($items);
        if (count($pairs) > 1) {
            $set('individual_dates', true);
            Notification::make()->warning()->persistent()
                ->title('Дати позицій різні, спільних не вийде')
                ->body('Щоб повернутися до спільних дат, зробіть дати всіх позицій однаковими. Зараз: '.implode('; ', $pairs).'.')
                ->send();

            return;
        }

        if ($pairs !== [] && ($first = collect($items)->first(fn ($i) => is_array($i) && filled($i['date_from'] ?? null)))) {
            $set('shared_from', $first['date_from']);
            $set('shared_to', $first['date_to'] ?? null);
        }
    }

    /**
     * The distinct "from – to" pairs among the lines, in order of appearance.
     * Lines with no date at all are not a pair.
     *
     * @param  iterable<mixed>  $items
     * @return list<string>
     */
    public static function pairs(iterable $items): array
    {
        $pairs = [];
        foreach ($items as $item) {
            if (! is_array($item) || (blank($item['date_from'] ?? null) && blank($item['date_to'] ?? null))) {
                continue;
            }
            $pairs[] = ($item['date_from'] ?? '…').' – '.($item['date_to'] ?? '…');
        }

        return array_values(array_unique($pairs));
    }

    /**
     * The lines as the operation takes them: with shared dates every line gets
     * the pair of the form, with individual ones the lines are left as typed.
     *
     * @param  array<array-key, array<string, mixed>>  $items
     * @param  array<string, mixed>  $form  the form state (or saved data): `individual_dates`, `shared_from`, `shared_to`
     * @return array<array-key, array<string, mixed>>
     */
    public static function expand(array $items, array $form): array
    {
        if (! empty($form['individual_dates'])) {
            return $items;
        }

        foreach ($items as $key => $item) {
            $items[$key]['date_from'] = $form['shared_from'] ?? null;
            $items[$key]['date_to'] = $form['shared_to'] ?? null;
        }

        return $items;
    }

    /**
     * The dates a line of the form is priced on, read from inside the line.
     *
     * @return array{0: mixed, 1: mixed} from, to
     */
    public static function lineDates(Get $get): array
    {
        return $get('../../individual_dates')
            ? [$get('date_from'), $get('date_to')]
            : [$get('../../shared_from'), $get('../../shared_to')];
    }

    /**
     * P-150: whether the component sits in the first line of the form. The empty
     * line's hint ("pick a product and dates") is said once, in that line; it
     * explains the empty space for every line after it.
     */
    public static function isFirstLine(Get $get, Component $component): bool
    {
        $key = last(explode('.', (string) $component->getContainer()->getStatePath()));
        $first = array_key_first(array_filter($get('../../items') ?? [], 'is_array'));

        return (string) $key === (string) $first;
    }

    /** The preview of one line, priced on the dates the line has in the form's current mode. */
    public static function previewOf(Get $get, ?int $exceptOrderId = null): ?array
    {
        [$from, $to] = self::lineDates($get);

        return OrderFormPresenter::line($get('product_id'), $from, $to, $get('quantity'), $exceptOrderId, $get('item_id'));
    }

    /**
     * The lines of the form as they will be saved, for the order total.
     *
     * @return array<array-key, array<string, mixed>>
     */
    public static function linesOf(Get $get): array
    {
        return self::expand($get('items') ?? [], [
            'individual_dates' => $get('individual_dates'),
            'shared_from' => $get('shared_from'),
            'shared_to' => $get('shared_to'),
        ]);
    }

    /** @return array<string, mixed> the dates part of a filled edit form: shared if the lines agree, individual if not */
    public static function fillFor(iterable $lines): array
    {
        $lines = collect($lines)->values();
        $individual = count(self::pairs($lines->all())) > 1;

        return [
            'individual_dates' => $individual,
            'shared_from' => $lines->first()['date_from'] ?? null,
            'shared_to' => $lines->first()['date_to'] ?? null,
        ];
    }
}

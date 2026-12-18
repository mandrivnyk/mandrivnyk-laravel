<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Access\PowerLayout;
use App\Modules\Rental\Fleet\HistoricalPeak;
use App\Modules\Rental\Fleet\Sheet\FleetModelMapRows;
use App\Modules\Rental\Models\CatalogueProduct;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use RuntimeException;

/**
 * docs/tasks/P-145-bulk-capacity.md: the capacity of the counted models, entered as a list.
 *
 * Lists the models that are counted (no unit-by-unit tracking) and have no units, filled or not
 * (P-171: a saved number is shown and can be corrected), one input per row, empty rows first. Writes `fleet_capacity` and nothing else: it never switches the
 * way a model is tracked (that is decided on the product card), never creates units, and goes
 * through the model, so the P-107/P-120 guard still has the last word.
 *
 * P-171: the empty field never erases a saved number; "already has a value" (allowed, it is a
 * correction) and "changed while you were typing" ($loaded versus the stored value) are two checks.
 *
 * The historical peak beside a row is a hint ("at least this many were booked at once"), never
 * the value: it is not put in the input when the page opens and not written on save. An empty
 * input writes nothing (empty is "unknown", P-107); `0` is a statement of its own and is saved.
 *
 * Access is the full-access role like the board and the fleet register (ADR 0028): the size of
 * the fleet is what ADR 0010 keeps behind the admin.
 */
class ModelCapacityScreen extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHashtag;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Місткість моделей');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Місткість моделей без поштучного обліку');
    }

    protected static ?string $slug = 'model-capacity';

    /** P-153: the setup group; it sorts before the instruction (999) and the project (1000), so Development stays alone last (P-81). */
    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 901;

    protected string $view = 'filament.rental.fleet.model-capacity';

    /**
     * product id => what is in the input. Filled on open with the capacity already saved
     * (P-171), so a saved number is seen and corrected where it was entered; rows without one
     * have no key at all.
     *
     * @var array<int|string, mixed>
     */
    public array $values = [];

    /**
     * product id => the capacity the row had when the screen was opened (null = none). This is
     * the baseline for "changed while you were typing" (P-171): the row was changed by someone
     * else when the stored value no longer equals this. It is a different question from "the
     * row already has a value" (which only means a correction, and is allowed). Locked: the
     * browser must not be able to forge the baseline and so bypass the check.
     *
     * @var array<int, int|null>
     */
    #[Locked]
    public array $loaded = [];

    public function mount(): void
    {
        $this->reload();
    }

    private function reload(): void
    {
        $this->loaded = [];
        $this->values = [];
        foreach (static::candidates() as $p) {
            $this->loaded[$p->id] = $p->fleet_capacity === null ? null : (int) $p->fleet_capacity;
            if ($p->fleet_capacity !== null) {
                $this->values[$p->id] = (string) (int) $p->fleet_capacity;
            }
        }
    }

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    /**
     * Every counted model without units, filled or not (P-171: a saved row must not vanish,
     * or it cannot be corrected). Two queries however many rows (the models with their names,
     * one), plus the peak (HistoricalPeak, one, shared with the fleet screen).
     *
     * @return Collection<int, CatalogueProduct>
     */
    public static function candidates(): Collection
    {
        return CatalogueProduct::query()
            ->where('tracks_units', false)
            ->whereDoesntHave('fleetUnits')
            ->with('translations')
            ->orderBy('id')
            ->get();
    }

    /**
     * Empty rows first (the work still to do is seen at once, not under a filter), then the
     * filled ones, each group by id.
     *
     * @return list<array{id:int,legacy_id:?int,name:string,peak:?int,capacity:?int}>
     */
    public function rows(): array
    {
        $peaks = app(HistoricalPeak::class)->all();

        $rows = static::candidates()->map(fn (CatalogueProduct $p) => [
            'id' => $p->id,
            'legacy_id' => $p->legacy_id === null ? null : (int) $p->legacy_id,
            'name' => FleetModelMapRows::name($p),
            'peak' => $peaks[$p->id] ?? null,
            'capacity' => $p->fleet_capacity === null ? null : (int) $p->fleet_capacity,
        ])->all();

        return array_merge(
            array_values(array_filter($rows, fn ($r) => $r['capacity'] === null)),
            array_values(array_filter($rows, fn ($r) => $r['capacity'] !== null)),
        );
    }

    public function save(): void
    {
        $entered = [];
        $errors = [];
        $kept = [];
        foreach ($this->values as $id => $raw) {
            $id = (int) $id;
            $text = is_string($raw) || is_int($raw) ? trim((string) $raw) : '';
            if ($text === '') {
                // An empty input never erases (P-171): clearing the field is not a way to remove
                // a saved number, and empty is "unknown", not zero (P-107).
                if (($this->loaded[$id] ?? null) !== null) {
                    $kept[] = $id;
                }

                continue;
            }
            if (! ctype_digit($text) || (int) $text > 4294967295) {
                $errors[$id] = $text;

                continue;
            }
            $number = (int) $text;
            if (array_key_exists($id, $this->loaded) && $this->loaded[$id] === $number) {
                continue; // not touched
            }
            $entered[$id] = $number;
        }

        if ($errors !== []) {
            Notification::make()->danger()->title(__('Нічого не збережено'))
                ->body(__('Місткість — ціле число від 0. Не прийнято: :items.', ['items' => implode(', ', array_map(fn ($v, $id) => __('товар :id: «:value»', ['id' => $id, 'value' => $v]), $errors, array_keys($errors)))]))
                ->persistent()->send();

            return;
        }
        if ($entered === []) {
            Notification::make()->warning()->title(__('Нічого не введено'))
                ->body(__('Нових чи змінених чисел немає. Порожнє поле нічого не пише й не стирає збереженого: порожнє означає «невідомо».').$this->keptNote($kept))->send();

            return;
        }

        $saved = 0;
        $skipped = [];
        $found = [];
        foreach (CatalogueProduct::query()->whereKey(array_keys($entered))->withExists('fleetUnits')->get() as $product) {
            $found[] = $product->id;
            $current = $product->fleet_capacity === null ? null : (int) $product->fleet_capacity;
            $seen = $this->loaded[$product->id] ?? null;

            if ($product->tracks_units || $product->fleet_units_exists) {
                $skipped[] = __('товар :id (за цей час його перевели на поштучний облік або в нього зʼявилися одиниці, рядок не чіпали)', ['id' => $product->id]);

                continue;
            }
            // "Changed while you were typing": the stored value is no longer what the screen
            // showed. Separate from "already has a value", which is just a correction.
            if ($current !== $seen) {
                $skipped[] = __('товар :id: число змінив хтось інший, поки ви набирали (було :was, стало :now, ваше :yours не записано)', ['id' => $product->id, 'was' => $seen ?? __('порожньо'), 'now' => $current ?? __('порожньо'), 'yours' => $entered[$product->id]]);

                continue;
            }
            try {
                $product->update(['fleet_capacity' => $entered[$product->id]]);
                $saved++;
            } catch (RuntimeException $e) {
                $skipped[] = __('товар :id: :message', ['id' => $product->id, 'message' => $e->getMessage()]);
            }
        }
        foreach (array_diff(array_keys($entered), $found) as $id) {
            $skipped[] = __('товару :id немає', ['id' => $id]);
        }

        $this->reload();
        $n = Notification::make()->title(__('Збережено моделей: :count', ['count' => $saved]))->persistent();
        if ($skipped === []) {
            $n->success();
            if ($kept !== []) {
                $n->body(ltrim($this->keptNote($kept)));
            }
        } else {
            $n->body(__('Не збережено: :items.', ['items' => implode('; ', $skipped)]).$this->keptNote($kept))->warning();
        }
        $n->send();
    }

    /** @param list<int> $kept */
    private function keptNote(array $kept): string
    {
        return $kept === [] ? '' : ' '.__('Поле очищено, але збережене число лишилося без змін: :items.', ['items' => implode(', ', $kept)]);
    }
}

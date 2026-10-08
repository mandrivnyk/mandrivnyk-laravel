<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Modules\Rental\Fleet\HistoricalPeak;
use App\Modules\Rental\Fleet\Sheet\FleetModelMapRows;
use App\Modules\Rental\Models\CatalogueProduct;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/**
 * docs/tasks/P-145-bulk-capacity.md: the capacity of the counted models, entered as a list.
 *
 * Lists the models that are counted (no unit-by-unit tracking), have no units and no entered
 * capacity, one input per row. Writes `fleet_capacity` and nothing else: it never switches the
 * way a model is tracked (that is decided on the product card), never creates units, and goes
 * through the model, so the P-107/P-120 guard still has the last word.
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

    protected static ?string $navigationLabel = 'Місткість моделей';

    protected static ?string $title = 'Місткість моделей без поштучного обліку';

    protected static ?string $slug = 'model-capacity';

    /** P-153: the setup group; it sorts before the instruction (999) and the project (1000), so Development stays alone last (P-81). */
    protected static string|\UnitEnum|null $navigationGroup = 'Наладка';

    protected static ?int $navigationSort = 901;

    protected string $view = 'filament.rental.fleet.model-capacity';

    /** @var array<int|string, mixed> product id => what the person typed; starts empty, always */
    public array $values = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasFullAccess();
    }

    /**
     * Counted models with nothing entered and no units. Two queries however many rows (the
     * models with their names, one), plus the peak (HistoricalPeak, one, shared with the fleet
     * screen).
     *
     * @return Collection<int, CatalogueProduct>
     */
    public static function candidates(): Collection
    {
        return CatalogueProduct::query()
            ->where('tracks_units', false)
            ->whereNull('fleet_capacity')
            ->whereDoesntHave('fleetUnits')
            ->with('translations')
            ->orderBy('id')
            ->get();
    }

    /** @return list<array{id:int,legacy_id:?int,name:string,peak:?int}> */
    public function rows(): array
    {
        $peaks = app(HistoricalPeak::class)->all();

        return static::candidates()->map(fn (CatalogueProduct $p) => [
            'id' => $p->id,
            'legacy_id' => $p->legacy_id === null ? null : (int) $p->legacy_id,
            'name' => FleetModelMapRows::name($p),
            'peak' => $peaks[$p->id] ?? null,
        ])->all();
    }

    public function save(): void
    {
        $entered = [];
        $errors = [];
        foreach ($this->values as $id => $raw) {
            $text = is_string($raw) || is_int($raw) ? trim((string) $raw) : '';
            if ($text === '') {
                continue;
            }
            if (! ctype_digit($text) || (int) $text > 4294967295) {
                $errors[(int) $id] = $text;

                continue;
            }
            $entered[(int) $id] = (int) $text;
        }

        if ($errors !== []) {
            Notification::make()->danger()->title('Нічого не збережено')
                ->body('Місткість — ціле число від 0. Не прийнято: '.implode(', ', array_map(fn ($v, $id) => "товар {$id}: «{$v}»", $errors, array_keys($errors))).'.')
                ->persistent()->send();

            return;
        }
        if ($entered === []) {
            Notification::make()->warning()->title('Нічого не введено')
                ->body('Порожній рядок не пише нічого: порожнє означає «невідомо».')->send();

            return;
        }

        $saved = 0;
        $skipped = [];
        foreach (CatalogueProduct::query()->whereKey(array_keys($entered))->get() as $product) {
            if ($product->tracks_units || $product->fleet_capacity !== null || $product->fleetUnits()->exists()) {
                $skipped[] = "товар {$product->id} (за цей час змінився, рядок не чіпали)";

                continue;
            }
            try {
                $product->update(['fleet_capacity' => $entered[$product->id]]);
                $saved++;
            } catch (RuntimeException $e) {
                $skipped[] = "товар {$product->id}: {$e->getMessage()}";
            }
        }
        $unknown = array_diff(array_keys($entered), CatalogueProduct::query()->whereKey(array_keys($entered))->pluck('id')->all());
        foreach ($unknown as $id) {
            $skipped[] = "товару {$id} немає";
        }

        $this->values = [];
        $n = Notification::make()->title("Збережено моделей: {$saved}")->persistent();
        if ($skipped === []) {
            $n->success();
        } else {
            $n->body('Не збережено: '.implode('; ', $skipped).'.')->warning();
        }
        $n->send();
    }
}

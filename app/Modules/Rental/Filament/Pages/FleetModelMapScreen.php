<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Access\PowerLayout;
use App\Modules\Rental\Fleet\Sheet\FleetModelMap;
use App\Modules\Rental\Fleet\Sheet\FleetModelMapRows;
use App\Modules\Rental\Models\CatalogueProduct;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use RuntimeException;

/**
 * docs/tasks/P-133-model-map-screen.md: an editor over `docs/migration/fleet-model-map.tsv` (P-126).
 *
 * The file stays the only home of the answer: there is no table behind this screen. It lists the
 * sheet models that have a quantity and no product yet, shows the machine's candidate with what it
 * is (published, variants, bookings), and writes the owner's choice into the file's `product_id`
 * cell. The candidate is never put into the choice: "Перенести" is a click, and nothing is saved
 * before "Зберегти". It creates no units: `rental:fleet:apply-sheet` does, after its dry run.
 *
 * Same trust as the other settings screens: full access (ADR 0028).
 */
class FleetModelMapScreen extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Відповідність моделей');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Відповідність моделей аркуша товарам');
    }

    protected static ?string $slug = 'fleet-model-map';

    /** P-153: the setup group; it sorts before the instruction (999) and the project (1000), so Development stays alone last (P-81). */
    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 900;

    public const DONE = 'Усі моделі аркуша з кількістю вже мають товар у файлі відповідності. Це кінець цієї роботи, а не поломка: лишилося запустити rental:fleet:apply-sheet (спершу сухий прогін).';

    public const NO_QUANTITIES = 'В аркуші немає жодної моделі з кількістю, тому зіставляти нічого. Перечитайте аркуш (rental:fleet:read-sheet).';

    public const COMMIT = 'Відповідність зберігається у файлі docs/migration/fleet-model-map.tsv у репозиторії. Після збереження файл треба закомітити: доки цього не зроблено, змін немає в git.';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * What each row held when the person was shown it: "sheet\tmodel" => product_id, null for an
     * empty row. A save is judged against this, not against the file as it is at save time, so a
     * decision made in the meantime is a conflict and is not overwritten unseen.
     *
     * @var array<string,int|null>
     */
    public array $baseline = [];

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    public function mount(): void
    {
        $screen = $this->screen();
        $this->baseline = $this->baselineOf($screen);
        $this->form->fill($this->initial($screen));
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    public static function field(string $key): string
    {
        return 'm'.md5($key);
    }

    /** @return array<string,int|null> */
    protected function baselineOf(array $screen): array
    {
        $out = [];
        foreach ($screen['rows'] as $row) {
            $out[$row['key']] = null;
        }
        foreach ($screen['decided'] as $row) {
            $out[$row['key']] = $row['product_id'];
        }

        return $out;
    }

    /** P-135: the select of a decided row starts on its decision; a pending row starts empty. @return array<string,int> */
    protected function initial(array $screen): array
    {
        $out = [];
        foreach ($screen['decided'] as $d) {
            $out[static::field($d['key'])] = $d['product_id'];
        }

        return $out;
    }

    /** @return array{rows:list<array<string,mixed>>,decided:list<array<string,mixed>>,withUnits:int,shortOnly:int,error:?string} */
    protected function screen(): array
    {
        try {
            return app(FleetModelMapRows::class)->build((string) config('fleet.proposal'), (string) config('fleet.model_map')) + ['error' => null];
        } catch (RuntimeException $e) {
            return ['rows' => [], 'decided' => [], 'withUnits' => 0, 'shortOnly' => 0, 'error' => $e->getMessage()];
        }
    }

    public function form(Schema $schema): Schema
    {
        $screen = $this->screen();
        $parts = [];
        foreach ([...$screen['rows'], ...array_map(fn (array $d) => $d + ['decided' => true], $screen['decided'])] as $row) {
            $field = static::field($row['key']);
            $parts[] = Section::make([
                View::make('filament.rental.fleet.model-map-row')->viewData(['row' => $row, 'field' => $field]),
                Select::make($field)
                    ->label(fn () => __('Товар'))
                    ->searchable()
                    ->preload()
                    ->placeholder(__('Не вибрано: рядок порожній, рішення немає'))
                    ->getSearchResultsUsing(fn (string $search): array => static::search($search))
                    ->getOptionLabelUsing(fn ($value): ?string => static::label((int) $value)),
            ]);
        }

        return $schema->components($parts);
    }

    /** @return array<int,string> every product whose name, slug or id matches; no limit, there are about 190 */
    public static function search(string $search): array
    {
        $q = CatalogueProduct::query()->with('translations')->orderBy('id');
        $search = trim($search);
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $q->where(function ($w) use ($like, $search) {
                $w->whereHas('translations', fn ($t) => $t->where('name', 'like', $like))
                    ->orWhere('slug', 'like', $like);
                if (ctype_digit($search)) {
                    $w->orWhere('id', (int) $search);
                }
            });
        }

        return $q->get()->mapWithKeys(fn (CatalogueProduct $p) => [$p->id => $p->id.' — '.FleetModelMapRows::name($p)])->all();
    }

    public static function label(int $id): ?string
    {
        $p = CatalogueProduct::query()->with('translations')->find($id);

        return $p ? $p->id.' — '.FleetModelMapRows::name($p) : null;
    }

    public function content(Schema $schema): Schema
    {
        $screen = $this->screen();
        $components = [
            Text::make(__(self::COMMIT)),
        ];
        if ($screen['error'] !== null) {
            $components[] = Text::make(__('Файл не прочитано: :error Створити його можна командою rental:fleet:apply-sheet --sync-map.', ['error' => $screen['error']]));
        } else {
            if ($screen['rows'] === []) {
                $components[] = Text::make($screen['withUnits'] === 0 && $screen['shortOnly'] === 0 ? __(self::NO_QUANTITIES) : __(self::DONE));
            } else {
                $short = count(array_filter($screen['rows'], fn ($r) => $r['short_name_only']));
                $components[] = Text::make(__('Моделей без товару: :count', ['count' => count($screen['rows'])]).($short > 0 ? __(', з них :short без кількості: вони дають лише коротку назву моделі, а не одиниці', ['short' => $short]) : '').__('. Кандидат лише підказка: перевірте три числа біля нього, особливо бронювання. Одиниць цей екран не створює.'));
            }
            if ($screen['decided'] !== []) {
                $components[] = Text::make(__('Вже зіставлено: :count (нижче, після моделей без товару). Рішення можна змінити або зняти: очистьте вибір, і рядок у файлі стане порожнім. Одиниць, що вже заведені, ні зміна, ні зняття не видаляє.', ['count' => count($screen['decided'])]));
            }
        }
        if ($screen['error'] === null && ($screen['rows'] !== [] || $screen['decided'] !== [])) {
            $components[] = Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label(fn () => __('Зберегти у файл'))->submit('save'),
                    ])->key('form-actions'),
                ]);
        }

        return $schema->components($components);
    }

    /** The candidate goes into the select only because a person pressed this. */
    public function takeCandidate(string $field, int $productId): void
    {
        $this->data[$field] = $productId;
    }

    /**
     * P-135: every shown row is compared with what it showed. A pending row may be filled; a decided
     * row may be changed or cleared (an emptied select is "no decision"; the candidate is never put
     * in its place). Nothing is dropped silently: whatever was not done is named, with the reason.
     */
    public function save(): void
    {
        $screen = $this->screen();
        $changes = [];
        $shown = [];
        foreach ([...$screen['rows'], ...$screen['decided']] as $row) {
            if (array_key_exists($row['key'], $this->baseline)) {
                $shown[$row['key']] = $row;
            }
        }
        $before = array_intersect_key($this->baseline, $shown);
        $refused = [];
        foreach ($shown as $key => $row) {
            $value = ((array) $this->data)[static::field($key)] ?? null;
            $to = is_numeric($value) && (int) $value > 0 ? (int) $value : null;
            if ($to !== null && ! CatalogueProduct::query()->whereKey($to)->exists()) {
                $refused[] = $row['model'].' '.__('(товару :product у каталозі немає)', ['product' => $to]);

                continue;
            }
            if ($to !== $before[$key]) {
                $changes[$key] = ['from' => $before[$key], 'to' => $to];
            }
        }

        $notes = [];
        if ($refused !== []) {
            $notes[] = __('Не прийнято, рядок лишився як був: :rows.', ['rows' => implode('; ', $refused)]);
        }
        if ($changes === []) {
            Notification::make()->warning()->title(__('Нічого не змінено'))
                ->body(trim(__('Жоден рядок не відрізняється від файлу, тому файл не чіпали.').' '.implode(' ', $notes)))->persistent()->send();
            $this->baseline = $this->baselineOf($screen);
            $this->data = $this->initial($screen);

            return;
        }

        $result = app(FleetModelMap::class)->change((string) config('fleet.model_map'), $changes);
        $fresh = $this->screen();
        $this->baseline = $this->baselineOf($fresh);
        $this->data = $this->initial($fresh);

        $done = count($result['written']) + count($result['cleared']) + count($result['appended']);
        $units = [];
        foreach ([...$result['written'], ...$result['cleared']] as $key) {
            $row = $shown[$key];
            if (($row['existing_units'] ?? 0) > 0) {
                $units[] = __(':model: за товаром :product уже заведено одиниць :units', ['model' => $row['model'], 'product' => $before[$key], 'units' => $row['existing_units']]);
            }
        }
        if ($units !== []) {
            $notes[] = __('Одиниці вже створені й лишилися на місці: :units. Якщо вони хибні, видаліть їх руками.', ['units' => implode('; ', $units)]);
        }
        if ($result['conflict'] !== []) {
            $notes[] = __('Не записано, бо файл за цей час змінили: :models. Рядки перечитано, перевірте й повторіть.', ['models' => implode(', ', array_map(fn ($k) => $shown[$k]['model'], array_keys($result['conflict'])))]);
        }
        if ($result['missing'] !== []) {
            $notes[] = __('Нема що знімати, рядка немає у файлі: :models.', ['models' => implode(', ', array_map(fn ($k) => $shown[$k]['model'], $result['missing']))]);
        }
        if ($result['unchanged'] !== []) {
            $notes[] = __('Вже було так у файлі: :models.', ['models' => implode(', ', array_map(fn ($k) => $shown[$k]['model'], $result['unchanged']))]);
        }

        if ($done === 0) {
            Notification::make()->danger()->title(__('Файл не змінено'))->body(implode(' ', $notes))->persistent()->send();

            return;
        }
        $head = __('Записано: :written, знято: :cleared, додано рядків: :appended.', ['written' => count($result['written']), 'cleared' => count($result['cleared']), 'appended' => count($result['appended'])]);
        $n = Notification::make()->title(__('Змінено рядків: :count', ['count' => $done]))
            ->body($head.' '.__('Файл docs/migration/fleet-model-map.tsv змінено: його треба закомітити.').' '.implode(' ', $notes))->persistent();
        ($notes === [] ? $n->success() : $n->warning())->send();
    }
}

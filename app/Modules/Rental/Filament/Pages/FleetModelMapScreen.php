<?php

namespace App\Modules\Rental\Filament\Pages;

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

    protected static ?string $navigationLabel = 'Відповідність моделей';

    protected static ?string $title = 'Відповідність моделей аркуша товарам';

    protected static ?string $slug = 'fleet-model-map';

    /** No group of its own: the Development screen must stay alone in the last one (P-81). */
    protected static ?int $navigationSort = 900;

    public const DONE = 'Усі моделі аркуша з кількістю вже мають товар у файлі відповідності. Це кінець цієї роботи, а не поломка: лишилося запустити rental:fleet:apply-sheet (спершу сухий прогін).';

    public const NO_QUANTITIES = 'В аркуші немає жодної моделі з кількістю, тому зіставляти нічого. Перечитайте аркуш (rental:fleet:read-sheet).';

    public const COMMIT = 'Відповідність зберігається у файлі docs/migration/fleet-model-map.tsv у репозиторії. Після збереження файл треба закомітити: доки цього не зроблено, змін немає в git.';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasFullAccess();
    }

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    public static function field(string $key): string
    {
        return 'm'.md5($key);
    }

    /** @return array{rows:list<array<string,mixed>>,withUnits:int,error:?string} */
    protected function screen(): array
    {
        try {
            return app(FleetModelMapRows::class)->build((string) config('fleet.proposal'), (string) config('fleet.model_map')) + ['error' => null];
        } catch (RuntimeException $e) {
            return ['rows' => [], 'withUnits' => 0, 'error' => $e->getMessage()];
        }
    }

    public function form(Schema $schema): Schema
    {
        $screen = $this->screen();
        $parts = [];
        foreach ($screen['rows'] as $row) {
            $field = static::field($row['key']);
            $parts[] = Section::make([
                View::make('filament.rental.fleet.model-map-row')->viewData(['row' => $row, 'field' => $field]),
                Select::make($field)
                    ->label('Товар')
                    ->searchable()
                    ->preload()
                    ->placeholder('Не вибрано: рядок лишається порожнім')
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
            Text::make(self::COMMIT),
        ];
        if ($screen['error'] !== null) {
            $components[] = Text::make('Файл не прочитано: '.$screen['error'].' Створити його можна командою rental:fleet:apply-sheet --sync-map.');
        } elseif ($screen['rows'] === []) {
            $components[] = Text::make($screen['withUnits'] === 0 ? self::NO_QUANTITIES : self::DONE);
        } else {
            $components[] = Text::make('Моделей без товару: '.count($screen['rows']).'. Кандидат лише підказка: перевірте три числа біля нього, особливо бронювання. Одиниць цей екран не створює.');
            $components[] = Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Зберегти у файл')->submit('save'),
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

    public function save(): void
    {
        $screen = $this->screen();
        $shown = [];
        foreach ($screen['rows'] as $row) {
            $shown[static::field($row['key'])] = $row['key'];
        }
        $decisions = [];
        foreach ((array) $this->data as $field => $value) {
            if (isset($shown[$field]) && is_numeric($value) && (int) $value > 0) {
                $decisions[$shown[$field]] = (int) $value;
            }
        }
        $decisions = array_filter($decisions, fn (int $id) => CatalogueProduct::query()->whereKey($id)->exists());
        if ($decisions === []) {
            Notification::make()->warning()->title('Нічого не вибрано')->send();

            return;
        }

        $result = app(FleetModelMap::class)->assign((string) config('fleet.model_map'), $decisions);
        $this->data = [];

        $n = count($result['written']) + count($result['appended']);
        $body = 'Файл docs/migration/fleet-model-map.tsv змінено: його треба закомітити.';
        if ($result['kept'] !== []) {
            $body .= ' Не перезаписано, бо вже заповнені: '.count($result['kept']).'.';
        }
        Notification::make()->success()->title("Записано рядків: {$n}")->body($body)->persistent()->send();
    }
}

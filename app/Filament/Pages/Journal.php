<?php

namespace App\Filament\Pages;

use App\Access\Journal\JournalEntry;
use App\Access\Journal\JournalFeed;
use App\Access\Journal\JournalRegistry;
use App\Access\PowerLayout;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use UnitEnum;

/**
 * P-280: what was done, when and by whom, in every journal at once. A page, not a resource: there is no
 * model behind it, and nothing on it writes. The journals are read where they are
 * ({@see JournalFeed}); the tabs, counts and filters come from {@see JournalRegistry}, so a journal
 * added there appears here with no change to this class or its view.
 *
 * Opened by full access only (the owner, 2026-10-13): the screen shows the acts of every person in every
 * section, access changes included, so no power can be what lets you in (ADR 0031 item 6).
 *
 * The only things that change here are the filters, kept in the address.
 */
class Journal extends Page
{
    use WithPagination;

    protected string $view = 'filament.pages.journal';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Журнал');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Журнал');
    }

    protected static ?string $slug = 'journal';

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 897;

    public const SHOW_IMPORTED = 'Показати й перенесене з легасі (записи без автора)';

    #[Url(as: 'tab', except: '')]
    public string $tab = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'actor', except: '')]
    public string $actor = '';

    #[Url(as: 'from', except: '')]
    public string $from = '';

    #[Url(as: 'to', except: '')]
    public string $to = '';

    #[Url(as: 'kind', except: '')]
    public string $kind = '';

    #[Url(as: 'legacy', except: false)]
    public bool $withImported = false;

    public static function canAccess(): bool
    {
        return PowerLayout::opensForFullAccess(auth()->user(), self::class);
    }

    public function getSubheading(): ?string
    {
        return __('Журнали зведено для читання. Змінити чи видалити запис тут не можна.');
    }

    public function updated(string $name): void
    {
        if ($name === 'tab') {
            $this->kind = '';
        }
        $this->resetPage();
    }

    private function feed(bool $withImported): JournalFeed
    {
        $known = JournalRegistry::find($this->tab) !== null;

        return new JournalFeed(
            tab: $known ? $this->tab : '',
            search: $this->search,
            actor: ctype_digit($this->actor) ? (int) $this->actor : null,
            from: $this->from,
            to: $this->to,
            kind: $this->kind,
            withImported: $withImported,
        );
    }

    #[Computed]
    public function entries(): LengthAwarePaginator
    {
        return $this->feed($this->withImported)->page($this->getPage());
    }

    /** @return array<string, int> rows of each journal under the filters as set */
    #[Computed]
    public function counts(): array
    {
        return $this->feed($this->withImported)->counts();
    }

    /** How many rows the toggle holds back: what is hidden now, so that it is said, not only a switch. */
    #[Computed]
    public function hiddenImported(): int
    {
        return $this->withImported ? 0 : array_sum($this->feed(true)->counts()) - array_sum($this->counts);
    }

    /** @return list<array{key: string, tab: string, count: int}> */
    #[Computed]
    public function tabs(): array
    {
        return array_map(fn ($source): array => ['key' => $source->key(), 'tab' => $source->tab(), 'count' => $this->counts[$source->key()] ?? 0], JournalRegistry::sources());
    }

    /** @return array<string, string> `journal:code` => words, for the journal of the tab or for all of them */
    #[Computed]
    public function kinds(): array
    {
        $out = [];
        foreach (JournalRegistry::sources() as $source) {
            if ($this->tab !== '' && $this->tab !== $source->key()) {
                continue;
            }
            foreach ($source->kinds() as $code => $label) {
                $out[$source->key().':'.$code] = ($this->tab === '' ? $source->tab().': ' : '').$label;
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    #[Computed]
    public function actors(): array
    {
        return JournalFeed::actors();
    }

    public function rowId(JournalEntry $entry): string
    {
        return $entry->source.'-'.$entry->id;
    }
}

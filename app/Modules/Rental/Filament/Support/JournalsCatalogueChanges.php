<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Catalogue\CatalogueJournal;
use Closure;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Model;

/**
 * P-279: what the Create/Edit pages of a product and of a category share to leave a line in the
 * journal of the catalogue. The words are read from the form of the page itself, hidden fields
 * included (see {@see journalFields()}), never kept in a copy.
 *
 * Edit pages define `journalSnapshot(Model): array` (the values the form shows, before and after);
 * create pages need none. Edit: {@see journalTakeBefore()} in `mutateFormDataBeforeSave` (nothing is written yet),
 * {@see journalWriteChanges()} at the end of `afterSave` (translations and tariff are written by
 * then). Create: {@see journalWriteCreated()} at the end of `afterCreate`.
 */
trait JournalsCatalogueChanges
{
    /** @var array<string, mixed> */
    private array $journalBefore = [];

    /** @return string `CatalogueEvent::PRODUCT` or `CatalogueEvent::CATEGORY` */
    abstract protected function journalSubject(): string;

    abstract protected function journalTitle(Model $record): string;

    protected function journalTakeBefore(): void
    {
        $this->journalBefore = $this->journalSnapshot($this->record);
    }

    protected function journalWriteChanges(): void
    {
        CatalogueJournal::record(
            auth()->user(),
            $this->journalSubject(),
            $this->record->id,
            $this->journalTitle($this->record->refresh()),
            $this->journalBefore,
            $this->journalSnapshot($this->record),
            $this->journalFields(),
        );
    }

    protected function journalWriteCreated(): void
    {
        CatalogueJournal::created(auth()->user(), $this->journalSubject(), $this->record->id, $this->journalTitle($this->record->refresh()));
    }

    /**
     * The columns of the record this form saves: the plain fields (no dot in the key) that are
     * dehydrated, i.e. not the derived article and price and not the id in legacy.
     *
     * @return list<string>
     */
    public function journalColumns(): array
    {
        $columns = [];
        foreach ($this->form->getFlatFields(withHidden: true) as $key => $field) {
            if (! str_contains((string) $key, '.') && $field->isDehydrated()) {
                $columns[] = (string) $key;
            }
        }

        return $columns;
    }

    /**
     * @return array<string, array{label: string, options: array<array-key, string>}> by key of the form
     */
    public function journalFields(): array
    {
        return self::inTheDefaultLanguage(fn (): array => $this->journalFieldsAsShown());
    }

    /**
     * P-673: a journal line is a RECORD, not a screen, so its words are always the default language's.
     *
     * The labels come from the form (P-279), and since P-673 a label is `fn () => __('…')` - resolved
     * when it is asked for. So asking for it with the locale held at `config('locales.default')` gives
     * the Ukrainian wording even while the member of staff works in German. Without this, a line saved
     * by a German-speaking colleague would read «Name: … → …» and sit for ever beside Ukrainian ones,
     * and nothing would ever go red: the journal is data, and data has no language switch.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private static function inTheDefaultLanguage(Closure $read): mixed
    {
        $previous = app()->getLocale();
        app()->setLocale((string) config('locales.default'));

        try {
            return $read();
        } finally {
            app()->setLocale($previous);
        }
    }

    /** @return array<string, array{label: string, options: array<array-key, string>}> */
    private function journalFieldsAsShown(): array
    {
        $tabs = [];
        $tierSection = null;
        foreach ($this->form->getFlatComponents(withActions: false, withHidden: true) as $component) {
            if ($component instanceof Tab) {
                $tabs[] = $component;
            }
            if ($component instanceof Section && $component->getHeading() !== null && self::holds($component, 'tariff_tiers.')) {
                $tierSection = (string) $component->getHeading();
            }
        }

        $fields = [];
        foreach ($this->form->getFlatFields(withHidden: true) as $key => $field) {
            $label = (string) $field->getLabel();
            if (preg_match('/^translations\.(\w+)\./', $key, $m)) {
                foreach ($tabs as $tab) {
                    if (self::holds($tab, "translations.{$m[1]}.")) {
                        $label .= ' ('.mb_strtolower((string) $tab->getLabel()).')';
                        break;
                    }
                }
            }
            if (str_starts_with($key, 'tariff_tiers.') && $tierSection !== null) {
                $label = $tierSection.', '.mb_strtolower($label);
            }
            $fields[$key] = [
                'label' => $label,
                'options' => method_exists($field, 'getOptions') ? array_map('strval', $field->getOptions()) : [],
            ];
        }

        return $fields;
    }

    /** Whether a tab or a section has a field of the form whose key contains `$part` among its children. */
    private static function holds(Tab|Section $holder, string $part): bool
    {
        foreach ($holder->getChildSchemas(true) as $schema) {
            foreach (array_keys($schema->getFlatFields(withHidden: true)) as $key) {
                if (str_contains((string) $key, $part)) {
                    return true;
                }
            }
        }

        return false;
    }
}

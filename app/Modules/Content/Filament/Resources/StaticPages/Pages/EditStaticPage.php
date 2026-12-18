<?php

namespace App\Modules\Content\Filament\Resources\StaticPages\Pages;

use App\Modules\Content\Filament\Resources\StaticPages\StaticPageResource;
use App\Modules\Content\Journal\StaticPageJournal;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Content\OurPages;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * P-550: the page, both languages in one form.
 *
 * The state is BUILT, not poured: `uk`/`ru` hold the editable fields of the translation of that language - the slug is not
 * among them - and saving walks the translations the page HAS: it never creates one, whatever the state says of a language
 * the page does not have.
 *
 * WHAT IS STORED IS WHAT WAS TYPED. Nothing here trims, strips, converts or re-encodes (Livewire itself skips Laravel's
 * TrimStrings and ConvertEmptyStringsToNull, see its HandleRequests). One exception, and it is a protection, not a
 * transformation: a browser turns every CRLF of a textarea into LF, and the legacy texts are full of CRLF (531 in the FAQ).
 * A field whose submitted text differs from the stored one ONLY in its line breaks is not a change, so saving a page after
 * touching its description does not rewrite the bytes of its content, and does not make an unedited page ours.
 *
 * Nothing changed = nothing written: no mark of ownership, no line in the journal.
 */
class EditStaticPage extends EditRecord
{
    protected static string $resource = StaticPageResource::class;

    public const FIELDS = ['name', 'title', 'description', 'content'];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();
        $state = ['is_published' => (bool) $record->is_published, 'in_info_strip' => (bool) $record->in_info_strip];
        foreach ($record->translations as $translation) {
            $state[$translation->locale] = array_intersect_key($translation->getAttributes(), array_flip(self::FIELDS));
        }

        return $state;
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var StaticPage $record */
        $changed = [];
        $statusChanged = false;
        $stripChanged = false;

        DB::transaction(function () use ($record, $data, &$changed, &$statusChanged, &$stripChanged): void {
            foreach ($record->translations as $translation) {
                $given = $data[$translation->locale] ?? null;
                if (! is_array($given)) {
                    continue;
                }
                $new = [];
                foreach (self::FIELDS as $field) {
                    $value = $given[$field] ?? null;
                    // title is NOT NULL (the empty string is its "none"); description is nullable and the importer stores an empty one as absent.
                    $value = $field === 'description' ? ($value === '' ? null : $value) : (string) ($value ?? '');
                    if (! self::sameText($translation->{$field}, $value)) {
                        $new[$field] = $value;
                    }
                }
                if ($new !== []) {
                    $translation->update($new);
                    $changed[$translation->locale] = array_keys($new);
                }
            }

            $published = (bool) ($data['is_published'] ?? false);
            if ($published !== (bool) $record->is_published) {
                $record->is_published = $published;
                $statusChanged = true;
            }

            // P-597: where the page is LINKED from - the strip above the header and the footer's column, one set for
            // both. Saved like the publication flag and journalled under a word of its own, because it is a
            // different fact: a page out of the strip still answers at its own address.
            $inStrip = (bool) ($data['in_info_strip'] ?? false);
            if ($inStrip !== (bool) $record->in_info_strip) {
                $record->in_info_strip = $inStrip;
                $stripChanged = true;
            }

            if ($changed !== [] || $statusChanged || $stripChanged) {
                $record->save();
                OurPages::mark($record);
            }
        });

        if ($changed !== [] || $statusChanged || $stripChanged) {
            $label = (string) ($record->translations->firstWhere('locale', 'uk') ?? $record->translations->first())?->name;
            StaticPageJournal::edited(auth()->user(), $record, $label, $changed, $statusChanged, $stripChanged);
        }

        return $record;
    }

    /** Equal, or equal but for CRLF against LF (what a browser does to a textarea on its own). */
    private static function sameText(?string $stored, ?string $given): bool
    {
        if ($stored === $given) {
            return true;
        }
        if ($stored === null || $given === null) {
            return false;
        }

        return str_replace("\r\n", "\n", $stored) === str_replace("\r\n", "\n", $given);
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return __('Сторінку збережено.');
    }
}

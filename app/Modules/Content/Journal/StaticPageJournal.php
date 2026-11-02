<?php

namespace App\Modules\Content\Journal;

use App\Models\User;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Content\Models\StaticPageEvent;

/**
 * P-550: writes the journal of static pages. A line is about a FACT: who, when, which page, which fields of which language,
 * by NAME. Nothing here receives a text, so nothing can leak into the journal and the journal cannot grow into a second copy
 * of the pages: the caller passes the names of the fields that changed, and the sentence is built from {@see FIELDS}.
 */
final class StaticPageJournal
{
    /** Fields of a translation the screen edits, with their names for a person. */
    public const FIELDS = [
        'name' => 'назва',
        'title' => 'SEO-заголовок',
        'description' => 'опис',
        'content' => 'вміст',
    ];

    public const LOCALES = ['uk' => 'українська', 'ru' => 'російська'];

    public const PUBLISHED = 'публікація';

    /** P-597: whether the page stands in the strip above the header and in the footer - the owner's set. */
    public const STRIP = 'смужка інфо-лінків';

    /**
     * @param  array<string, list<string>>  $fields  locale => keys of {@see FIELDS} that changed
     * @param  bool  $status  whether the publication flag changed
     * @param  bool  $strip  whether the page was put into the strip and the footer, or taken out (P-597)
     */
    public static function edited(?User $actor, StaticPage $page, string $label, array $fields, bool $status, bool $strip = false): void
    {
        $parts = [];
        foreach (self::LOCALES as $locale => $word) {
            $names = [];
            foreach (self::FIELDS as $key => $name) {
                if (in_array($key, $fields[$locale] ?? [], true)) {
                    $names[] = $name;
                }
            }
            if ($names !== []) {
                $parts[] = $word.': '.implode(', ', $names);
            }
        }
        if ($status) {
            $parts[] = self::PUBLISHED;
        }
        // Its own word, and not folded into «публікація»: a page can be out of the strip and still answer, and a
        // line that said «публікація» for it would be a false record of what the owner did.
        if ($strip) {
            $parts[] = self::STRIP;
        }
        if ($parts === []) {
            return;
        }

        StaticPageEvent::create([
            'actor_id' => $actor?->id,
            'static_page_id' => $page->id,
            'page_label' => $label,
            'type' => StaticPageEvent::EDITED,
            'occurred_at' => now(),
            'note' => "Сторінку «{$label}» змінено — ".implode('; ', $parts),
        ]);
    }
}

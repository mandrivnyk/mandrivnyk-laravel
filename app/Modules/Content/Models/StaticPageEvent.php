<?php

namespace App\Modules\Content\Models;

use App\Models\User;
use App\Modules\Content\Journal\StaticPageJournal;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P-550 / ADR 0013: one line of the journal of static pages. History: a line is neither corrected nor erased. It says THAT a
 * page was changed and which fields, by name - never a text; the text lives in the page. Written only by
 * {@see StaticPageJournal}.
 */
#[Fillable(['actor_id', 'static_page_id', 'page_label', 'type', 'occurred_at', 'note'])]
class StaticPageEvent extends Model
{
    public const EDITED = 'edited';

    /** What stands in the "who" cell when nobody was logged in. */
    public const SHELL_ACTOR = 'з оболонки сервера';

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('A line of the static pages journal is not edited (P-550).');
        });
        static::deleting(function (): never {
            throw new LogicException('A line of the static pages journal is not deleted (P-550).');
        });
    }

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(StaticPage::class, 'static_page_id');
    }

    /** Load `actor` first: no query here. */
    public function actorLabel(): string
    {
        return $this->actor?->name ?? self::SHELL_ACTOR;
    }
}

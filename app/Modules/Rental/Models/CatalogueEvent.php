<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use App\Modules\Rental\Catalogue\CatalogueJournal;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P-279 / ADR 0013: one line of the journal of the catalogue, an action of a person in the admin on
 * a product or a category. History: a line is neither corrected nor erased (as the order journal,
 * P-220); the next line is the correction. Written only by
 * {@see CatalogueJournal}; the import never writes here.
 */
#[Fillable(['subject', 'subject_id', 'subject_label', 'type', 'actor_id', 'field', 'label', 'old_value', 'new_value', 'occurred_at'])]
class CatalogueEvent extends Model
{
    /** What stands in the "who" cell when nobody was logged in. */
    public const SHELL_ACTOR = 'з оболонки сервера';

    public const PRODUCT = 'product';

    public const CATEGORY = 'category';

    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const DELETED = 'deleted';

    /** A value longer than this is cut in the sentence; the whole of it stays in the row. */
    public const SAID_LENGTH = 120;

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('A line of the catalogue journal is not edited (P-279).');
        });
        static::deleting(function (): never {
            throw new LogicException('A line of the catalogue journal is not deleted (P-279).');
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

    /** Load `actor` first: no query here. */
    public function actorLabel(): string
    {
        return $this->actor?->name ?? self::SHELL_ACTOR;
    }

    /** "Застава, грн: «3700» → «4000»", or "Товар створено" / "Категорія видалена". */
    public function sentence(): string
    {
        $category = $this->subject === self::CATEGORY;

        return match ($this->type) {
            self::CREATED => $category ? 'Категорія створена' : 'Товар створено',
            self::DELETED => $category ? 'Категорія видалена' : 'Товар видалено',
            default => ($this->label ?? $this->field).': '.self::said($this->old_value).' → '.self::said($this->new_value),
        };
    }

    private static function said(?string $value): string
    {
        if ($value === null || $value === '') {
            return 'порожньо';
        }

        return '«'.mb_strimwidth($value, 0, self::SAID_LENGTH, '…').'»';
    }
}

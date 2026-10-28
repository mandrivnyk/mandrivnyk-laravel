<?php

namespace App\Modules\Suppliers\Models;

use App\Models\User;
use App\Modules\Suppliers\Journal\StockSyncSupplierJournal;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P-523 / ADR 0013: one line of the journal of supplier credentials. History: a line is neither corrected nor erased.
 * It says THAT credentials were replaced or erased and which fields, by name - never a value. Written only by
 * {@see StockSyncSupplierJournal}.
 */
#[Fillable(['actor_id', 'profile_code', 'type', 'occurred_at', 'note'])]
class StockSyncSupplierEvent extends Model
{
    public const REPLACED = 'replaced';

    public const ERASED = 'erased';

    /** P-535: the profile itself was deleted. The line outlives it: `profile_code` is text, not a foreign key. */
    public const DELETED = 'deleted';

    /** What stands in the "who" cell when nobody was logged in. */
    public const SHELL_ACTOR = 'з оболонки сервера';

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('A line of the supplier credentials journal is not edited (P-523).');
        });
        static::deleting(function (): never {
            throw new LogicException('A line of the supplier credentials journal is not deleted (P-523).');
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
}

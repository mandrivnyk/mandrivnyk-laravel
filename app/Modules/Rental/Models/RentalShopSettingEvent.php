<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use App\Modules\Rental\Settings\ShopSettingsJournal;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P-277 / ADR 0013: one line of the journal of the rental settings. History: a line is neither
 * corrected nor erased (as the order journal, P-220); the next line is the correction. Written
 * only by {@see ShopSettingsJournal}.
 */
#[Fillable(['actor_id', 'field', 'occurred_at', 'note'])]
class RentalShopSettingEvent extends Model
{
    /** What stands in the "who" cell when nobody was logged in. */
    public const SHELL_ACTOR = 'з оболонки сервера';

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('A line of the settings journal is not edited (P-277).');
        });
        static::deleting(function (): never {
            throw new LogicException('A line of the settings journal is not deleted (P-277).');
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

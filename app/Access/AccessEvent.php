<?php

namespace App\Access;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P-272 / ADR 0013: one line of the journal of access. History: a line is neither corrected nor
 * erased (as the order journal, P-220); the next line is the correction. Never made by hand: the
 * five actions in App\Access\Actions write it, through {@see AccessJournal}.
 */
#[Fillable(['actor_id', 'user_id', 'role_code', 'type', 'occurred_at', 'note'])]
class AccessEvent extends Model
{
    /** What stands in the "who" cell when nobody was logged in: the operator of the server (`user:role`). */
    public const SHELL_ACTOR = 'з оболонки сервера';

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('A line of the access journal is not edited (P-272).');
        });
        static::deleting(function (): never {
            throw new LogicException('A line of the access journal is not deleted (P-272).');
        });
    }

    protected function casts(): array
    {
        return [
            'type' => AccessEventType::class,
            'occurred_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** The name of the actor, or the words for "no person". Load `actor` first: no query here. */
    public function actorLabel(): string
    {
        return $this->actor?->name ?? self::SHELL_ACTOR;
    }
}

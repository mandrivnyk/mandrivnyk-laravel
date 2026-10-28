<?php

namespace App\Modules\Customers\Models;

use App\Models\User;
use App\Modules\Customers\ClientJournal;
use App\Modules\Orders\Models\Order;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P-278 / ADR 0013: one line of the journal of a client, a corrected name or phone. History: a line
 * is neither corrected nor erased (as the order journal, P-220); the next line is the correction.
 * Written only by {@see ClientJournal}.
 */
#[Fillable(['client_id', 'actor_id', 'order_id', 'field', 'old_value', 'new_value', 'occurred_at'])]
class ClientEvent extends Model
{
    /** What stands in the "who" cell when nobody was logged in. */
    public const SHELL_ACTOR = 'з оболонки сервера';

    /** The words of the fields the journal keeps, the same as the card's. */
    public const FIELDS = ['name' => 'Імʼя', 'phone' => 'Телефон'];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('A line of the client journal is not edited (P-278).');
        });
        static::deleting(function (): never {
            throw new LogicException('A line of the client journal is not deleted (P-278).');
        });
    }

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Load `actor` first: no query here. */
    public function actorLabel(): string
    {
        return $this->actor?->name ?? self::SHELL_ACTOR;
    }

    /** "Телефон: «old» → «new»": the field in words, the old value first. */
    public function sentence(): string
    {
        return (self::FIELDS[$this->field] ?? $this->field).': '.self::said($this->old_value).' → '.self::said($this->new_value);
    }

    private static function said(?string $value): string
    {
        return $value === null || $value === '' ? 'порожньо' : "«{$value}»";
    }
}

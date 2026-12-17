<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Access\AccessRefused;
use App\Access\Power;
use App\Enums\OrderCardBlock;
use App\Enums\OrderCardWidth;
use App\Enums\OrderItemColumn;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'order_card_width' => OrderCardWidth::class,
            'board_notes_open' => 'boolean',
            'orders_list_width' => 'integer',
        ];
    }

    /**
     * P-672: the panel's interface language for this user (ADR 0041).
     *
     * `config('locales.default')` until the person chooses, and also whenever the stored code is not
     * one the panel offers: the allowed set is `config('locales.admin')` and it is checked HERE, not
     * in the column, because a list is cheaper to change than a schema. Not mass-assignable - only
     * the switch in the user menu writes it, like every other preference on this row.
     */
    public function adminLocale(): string
    {
        $chosen = (string) ($this->locale ?? '');

        return in_array($chosen, (array) config('locales.admin'), true)
            ? $chosen
            : (string) config('locales.default');
    }

    /**
     * P-156: whether the occupancy board's caveats are unfolded for this user; folded until chosen.
     * Not mass-assignable on purpose: only the board's own toggle writes it.
     */
    public function boardNotesOpen(): bool
    {
        return (bool) ($this->board_notes_open ?? false);
    }

    /**
     * P-158: the width this user chose for the order card; 'narrow' until chosen.
     * Not mass-assignable on purpose: only the card's own switch writes it.
     */
    public function orderCardWidth(): OrderCardWidth
    {
        return $this->order_card_width ?? OrderCardWidth::Narrow;
    }

    /**
     * P-241: the width in pixels this user pulled the list of orders to; null until pulled.
     * Not mass-assignable on purpose: only the list's own edge writes it.
     */
    public function ordersListWidth(): ?int
    {
        return $this->orders_list_width === null ? null : (int) $this->orders_list_width;
    }

    /**
     * P-159: the order of the order card's blocks for this user, always all six.
     * Not mass-assignable on purpose: only the card's own drag and reset write it.
     *
     * @return list<OrderCardBlock>
     */
    public function orderCardBlocks(): array
    {
        return OrderCardBlock::parse($this->order_card_blocks);
    }

    /**
     * P-293: the same stored value read with the width of each block: block value => columns, in the
     * order of the card. The order and the widths are one string, so they cannot disagree.
     *
     * @return array<string, int>
     */
    public function orderCardSpans(): array
    {
        return OrderCardBlock::spans($this->order_card_blocks);
    }

    /**
     * P-283: the order of the eight movable columns of the "Позиції" block, always all eight; garbage
     * stored there reads as the default order. Not mass-assignable on purpose: only the block's own
     * drag and reset write it.
     *
     * @return list<OrderItemColumn>
     */
    public function orderItemColumns(): array
    {
        return OrderItemColumn::parse($this->order_item_columns);
    }

    /**
     * P-249 / ADR 0031: the panel lets in whoever holds at least one power. No role, or a role
     * with no powers, is outside: an empty role is not a special state, it simply does not let in.
     * Nobody gets in by default, including a freshly registered user (ADR 0018).
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->powers() !== [];
    }

    /**
     * P-248 / ADR 0031: the code of the user's role (`roles.code`), or null for none. A built-in
     * role's enum is accepted when assigning ('role' => UserRole::FullAccess) and stored as its
     * code; reading always gives the plain code, since roles are rows and not a closed enum.
     */
    protected function role(): Attribute
    {
        return Attribute::make(
            get: fn (UserRole|string|null $value) => $value instanceof UserRole ? $value->value : $value,
            set: fn (UserRole|string|null $value) => $value instanceof UserRole ? $value->value : $value,
        )->withoutObjectCaching();
    }

    /** The role row, for names and for the set of powers. */
    public function accessRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role', 'code');
    }

    /** @var array<string, list<Power>> */
    private array $powerMemo = [];

    /**
     * P-248 / ADR 0031: the powers of this user, from the role they hold; none without a role.
     * Remembered per role code on this instance, so a page that asks a dozen abilities pays one query.
     *
     * @return list<Power>
     */
    public function powers(): array
    {
        $code = $this->role;
        if ($code === null) {
            return [];
        }

        return $this->powerMemo[$code] ??= Role::powersOfCode($code);
    }

    public function holdsPower(Power $power): bool
    {
        return in_array($power, $this->powers(), true);
    }

    /**
     * P-67 / ADR 0028, restated by ADR 0031: full access is a role that holds every power.
     * Used where "may do anything" is the question; the abilities themselves ask a power.
     */
    public function hasFullAccess(): bool
    {
        return count($this->powers()) === count(Power::cases());
    }

    /**
     * P-248 / ADR 0031 item 7: access is revoked, not deleted. The user stands as the actor in
     * the journals (ADR 0013), and a deleted row would leave those entries without an author.
     */
    protected static function booted(): void
    {
        static::deleting(function (User $user): never {
            throw new AccessRefused('Користувача не видаляють: він записаний автором у журналах. Доступ відкликають.');
        });
    }
}

<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\OrderCardBlock;
use App\Enums\OrderCardWidth;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'is_staff', 'role'])]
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
            'is_staff' => 'boolean',
            'role' => UserRole::class,
            'order_card_width' => OrderCardWidth::class,
            'board_notes_open' => 'boolean',
        ];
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
     * P-07 / ADR 0018: admin panel access is gated by this explicit flag,
     * granted deliberately via `php artisan user:staff {email}` — nobody
     * gets it by default, including a freshly registered user.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return (bool) $this->is_staff;
    }

    /**
     * P-67 / ADR 0028: clients and orders show personal data; only this role
     * sees them. No role means no access.
     */
    public function hasFullAccess(): bool
    {
        return $this->role === UserRole::FullAccess;
    }
}

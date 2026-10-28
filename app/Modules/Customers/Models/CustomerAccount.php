<?php

namespace App\Modules\Customers\Models;

use App\Models\User;
use App\Modules\Customers\Notifications\ResetAccountPassword;
use App\Modules\Customers\Notifications\VerifyAccountEmail;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * P-423 / ADR 0036: the buyer's account, guard `customer`. NOT a {@see User}: it has no role, no
 * panel settings and no way into the admin panel (that asks guard `web`, and `canAccessPanel` lives on User).
 *
 * Mail goes in the language of the page the buyer was on: the notifications take `app()->getLocale()` at the
 * moment they are made, which the storefront's middleware has set from the address (ADR 0009).
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class CustomerAccount extends Authenticatable implements CanResetPasswordContract, MustVerifyEmail
{
    use CanResetPassword, MustVerifyEmailTrait, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * The client rows this account owns - several, because one person stands as one row per order from the site.
     * Empty on a new account; the claim by phone (P-426) fills it. Unique `client_id` in the pivot keeps a client
     * row with one owner at most.
     */
    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'customer_account_client', 'customer_account_id', 'client_id')->withTimestamps();
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyAccountEmail(app()->getLocale()));
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetAccountPassword((string) $token, app()->getLocale()));
    }
}

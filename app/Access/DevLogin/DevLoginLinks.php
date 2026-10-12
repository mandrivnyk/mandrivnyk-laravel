<?php

namespace App\Access\DevLogin;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * P-247: issues and redeems the one-time links. Never creates a user and never touches a role: it only
 * stores a hash of a random token for a user that already exists, and on redemption hands that user back.
 */
final class DevLoginLinks
{
    /** Long enough for any check, shorter than a forgotten window. */
    public const LIFETIME_MINUTES = 15;

    public const TOKEN_LENGTH = 48;

    /** @return string the plain token; it exists only in this return value */
    public function issue(User $user): string
    {
        $token = Str::random(self::TOKEN_LENGTH);

        DevLoginLink::create([
            'user_id' => $user->id,
            'token_hash' => self::hash($token),
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES),
        ]);

        return $token;
    }

    /**
     * Spends the token. The single UPDATE both checks and spends it, so two simultaneous requests cannot
     * both win; at the very instant of expiry the link is already dead.
     */
    public function redeem(string $token, ?string $ip): ?User
    {
        if (strlen($token) !== self::TOKEN_LENGTH) {
            return null;
        }

        $hash = self::hash($token);
        $spent = DevLoginLink::query()
            ->where('token_hash', $hash)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now(), 'used_ip' => $ip]);

        if ($spent !== 1) {
            return null;
        }

        return DevLoginLink::query()->where('token_hash', $hash)->first()?->user;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}

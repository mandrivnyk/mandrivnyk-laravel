<?php

namespace App\Access\DevLogin;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P-247: one issued link, and after its use the trace of the entry: `used_at` (when), `user_id` (whom),
 * `used_ip` (from which address). The token itself is never stored, only its sha256.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $used_at
 * @property string|null $used_ip
 */
class DevLoginLink extends Model
{
    protected $table = 'dev_login_links';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

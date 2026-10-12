<?php

namespace App\Models;

use App\Access\Power;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * P-248 / ADR 0031: a role is a row — a name a person reads, a flag for the built-in one, and a
 * set of powers. The key is the short code that `users.role` already holds ('full_access',
 * 'catalogue_only'), so the two roles that existed need no conversion.
 *
 * The built-in role holds every power BY DEFINITION and has no `role_powers` rows: a power added
 * to the code later reaches it with no migration, so the owner can never be locked out of a new
 * screen by a missing row. For every other role the rows are the set.
 */
#[Fillable(['code', 'name', 'is_builtin'])]
class Role extends Model
{
    public const FULL_ACCESS = 'full_access';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['is_builtin' => 'boolean'];
    }

    /**
     * P-258: the roles list in ONE query: how many users hold each role and the stored power codes
     * (comma-joined), so the screen asks nothing per row.
     */
    public function scopeForListing(Builder $query): Builder
    {
        return $query
            ->select('roles.*')
            ->selectSub(DB::table('users')->selectRaw('count(*)')->whereColumn('users.role', 'roles.code'), 'holders_count')
            ->selectSub(DB::table('role_powers')->selectRaw("group_concat(power order by power separator ',')")->whereColumn('role_powers.role', 'roles.code'), 'power_codes');
    }

    /** @return list<Power> */
    public function powers(): array
    {
        return $this->is_builtin ? Power::cases() : self::storedPowers($this->code);
    }

    public function holds(Power $power): bool
    {
        return in_array($power, $this->powers(), true);
    }

    /** True when the role holds all of the powers: the built-in one, or one that was given them all. */
    public function isFullAccess(): bool
    {
        return count($this->powers()) === count(Power::cases());
    }

    /**
     * Replaces the set of a role. Unknown power codes are refused here, not stored: a code the
     * program does not know would grant nothing and look like a grant.
     *
     * @param  list<Power|string>  $powers
     */
    public function setPowers(array $powers): void
    {
        $codes = array_values(array_unique(array_map(
            fn (Power|string $p) => Power::from($p instanceof Power ? $p->value : $p)->value,
            $powers,
        )));

        DB::transaction(function () use ($codes) {
            DB::table('role_powers')->where('role', $this->code)->delete();
            DB::table('role_powers')->insert(array_map(fn (string $c) => ['role' => $this->code, 'power' => $c], $codes));
        });
    }

    /**
     * Powers of a role by its code, ONE query (the answer is asked on every page). A stored code
     * the program does not know is skipped: it grants nothing. A code with no row grants nothing.
     *
     * @return list<Power>
     */
    public static function powersOfCode(?string $code): array
    {
        if ($code === null) {
            return [];
        }

        $rows = DB::table('roles')
            ->leftJoin('role_powers', 'role_powers.role', '=', 'roles.code')
            ->where('roles.code', $code)
            ->get(['roles.is_builtin as is_builtin', 'role_powers.power as power']);

        if ($rows->isEmpty()) {
            return [];
        }
        if ($rows->first()->is_builtin) {
            return Power::cases();
        }

        return array_values(array_filter(array_map(
            fn (?string $p) => $p === null ? null : Power::tryFrom($p),
            $rows->pluck('power')->all(),
        )));
    }

    /** @return list<Power> */
    private static function storedPowers(string $code): array
    {
        return array_values(array_filter(array_map(
            fn (string $p) => Power::tryFrom($p),
            DB::table('role_powers')->where('role', $code)->pluck('power')->all(),
        )));
    }

    /**
     * Codes of every role that holds all the powers: what "full access" means, said once.
     *
     * @return list<string>
     */
    public static function fullAccessCodes(): array
    {
        return DB::table('roles')->pluck('code')->filter(
            fn (string $code) => count(self::powersOfCode($code)) === count(Power::cases()),
        )->values()->all();
    }
}

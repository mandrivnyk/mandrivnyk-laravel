<?php

namespace App\Access;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * P-272: writes the lines of the journal of access, and finds the words for them. A line is a
 * sentence for the question "who gave whom access", not a list of changed fields. Powers are
 * named by the owner's words ({@see Power::label()}), never by their codes.
 *
 * Called by the actions INSIDE their transaction: a change that is undone leaves no line.
 */
final class AccessJournal
{
    public static function roleCreated(?User $actor, Role $role): void
    {
        $labels = self::labels($role->powers());
        $note = "Роль «{$role->name}» створено".($labels === [] ? ' без повноважень' : ': '.implode(', ', $labels));

        self::write($actor, AccessEventType::RoleCreated, $note, roleCode: $role->code);
    }

    /**
     * @param  list<Power>  $before
     * @param  list<Power>  $after
     */
    public static function roleUpdated(?User $actor, Role $role, string $oldName, array $before, array $after): void
    {
        $parts = [];
        if ($oldName !== $role->name) {
            $parts[] = "перейменовано з «{$oldName}»";
        }
        $added = self::labels(array_values(array_filter($after, fn (Power $p) => ! in_array($p, $before, true))));
        $removed = self::labels(array_values(array_filter($before, fn (Power $p) => ! in_array($p, $after, true))));
        if ($added !== []) {
            $parts[] = 'додано '.self::quoted($added);
        }
        if ($removed !== []) {
            $parts[] = 'прибрано '.self::quoted($removed);
        }

        self::write($actor, AccessEventType::RoleUpdated, "Роль «{$role->name}»: ".($parts === [] ? 'без змін' : implode(', ', $parts)), roleCode: $role->code);
    }

    public static function roleDeleted(?User $actor, Role $role): void
    {
        self::write($actor, AccessEventType::RoleDeleted, "Роль «{$role->name}» видалено", roleCode: $role->code);
    }

    public static function granted(?User $actor, User $target, Role $role): void
    {
        self::write($actor, AccessEventType::Granted, "Доступ надано: роль «{$role->name}»", userId: $target->id);
    }

    public static function revoked(?User $actor, User $target): void
    {
        self::write($actor, AccessEventType::Revoked, 'Доступ відкликано', userId: $target->id);
    }

    /** How many lines the screens show; the rest is said by a number. */
    public const SHOWN = 50;

    /**
     * The newest lines about a user or a role, the actor loaded with them (`with`, not per line):
     * two queries however many lines there are, plus one count for what is not shown.
     *
     * @return array{lines: Collection<int, AccessEvent>, more: int}
     */
    public static function about(User|Role $subject): array
    {
        $query = AccessEvent::query()->where(
            $subject instanceof User ? 'user_id' : 'role_code',
            $subject instanceof User ? $subject->id : $subject->code,
        );
        $lines = (clone $query)->with('actor')->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::SHOWN)->get();

        return ['lines' => $lines, 'more' => $lines->count() < self::SHOWN ? 0 : max(0, $query->count() - self::SHOWN)];
    }

    private static function write(?User $actor, AccessEventType $type, string $note, ?int $userId = null, ?string $roleCode = null): void
    {
        AccessEvent::create([
            'actor_id' => $actor?->id,
            'user_id' => $userId,
            'role_code' => $roleCode,
            'type' => $type,
            'occurred_at' => now(),
            'note' => $note,
        ]);
    }

    /**
     * @param  list<Power>  $powers
     * @return list<string>
     */
    private static function labels(array $powers): array
    {
        $held = array_map(fn (Power $p) => $p->value, $powers);

        return array_map(
            fn (Power $p) => $p->label(),
            array_values(array_filter(Power::cases(), fn (Power $p) => in_array($p->value, $held, true))),
        );
    }

    /** @param  list<string>  $labels */
    private static function quoted(array $labels): string
    {
        return implode(', ', array_map(fn (string $l) => "«{$l}»", $labels));
    }
}

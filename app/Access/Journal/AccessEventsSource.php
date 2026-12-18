<?php

namespace App\Access\Journal;

use App\Access\AccessEvent;
use App\Access\AccessEventType;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Role;
use App\Models\User;

/**
 * P-280: the journal of access (P-272) for the screen of journals. It has a `note`, which is the sentence.
 * A role has a page; a user has none (the users screen is a list), so a line about a user opens that list.
 */
class AccessEventsSource implements JournalSource
{
    public function key(): string
    {
        return 'access';
    }

    public function tab(): string
    {
        return __('Доступ');
    }

    public function model(): string
    {
        return AccessEvent::class;
    }

    public function importedCondition(): ?string
    {
        return null;
    }

    public function kindColumn(): ?string
    {
        return 'type';
    }

    public function kinds(): array
    {
        return [
            AccessEventType::RoleCreated->value => __('Роль створено'),
            AccessEventType::RoleUpdated->value => __('Роль змінено'),
            AccessEventType::RoleDeleted->value => __('Роль видалено'),
            AccessEventType::Granted->value => __('Доступ надано'),
            AccessEventType::Revoked->value => __('Доступ відкликано'),
        ];
    }

    public function searchColumns(): array
    {
        return ['note', 'role_code'];
    }

    public function entries(array $ids): array
    {
        $events = AccessEvent::query()->with('actor')->whereKey($ids)->get();
        $roles = Role::query()->whereIn('code', $events->pluck('role_code')->filter()->unique())->get()->keyBy('code');
        $users = User::query()->whereIn('id', $events->pluck('user_id')->filter()->unique())->get()->keyBy('id');

        $out = [];
        foreach ($events as $event) {
            if ($event->role_code !== null) {
                $role = $roles[$event->role_code] ?? null;
                $subject = $role === null ? __('Роль «:name» (вже видалена)', ['name' => $event->role_code]) : __('Роль «:name»', ['name' => $role->name]);
                $url = $role === null ? null : RoleResource::getUrl('edit', ['record' => $role->code]);
            } else {
                $user = $users[$event->user_id] ?? null;
                $subject = __('Користувач :name', ['name' => $user?->name ?? __('вже видалений')]);
                $url = UserResource::getUrl('index');
            }

            $out[$event->id] = new JournalEntry(
                $this->key(), $event->id, $event->occurred_at,
                $event->actorLabel(), $event->actor !== null,
                $subject, $url, (string) $event->note,
                $this->kinds()[$event->type->value] ?? $event->type->value,
            );
        }

        return $out;
    }
}

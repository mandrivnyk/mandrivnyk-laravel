<?php

namespace App\Filament\Resources\Roles\Pages;

use App\Access\AccessRefused;
use App\Access\Actions\CreateRole;
use App\Filament\Resources\Roles\RoleResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class CreateRolePage extends CreateRecord
{
    protected static string $resource = RoleResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Нова роль');
    }

    /** The rules are the action's; the actor is the real user, never null (null is the server shell). */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return (new CreateRole)(auth()->user(), $data['name'], $data['powers'] ?? []);
        } catch (AccessRefused|AuthorizationException $e) {
            RoleResource::refusal($e);
            $this->halt();
        }
    }
}

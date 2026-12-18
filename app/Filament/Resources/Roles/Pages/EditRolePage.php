<?php

namespace App\Filament\Resources\Roles\Pages;

use App\Access\AccessRefused;
use App\Access\Actions\UpdateRole;
use App\Filament\Resources\Roles\RoleResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class EditRolePage extends EditRecord
{
    protected static string $resource = RoleResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Змінити роль');
    }

    /**
     * The built-in role has no form. Opening it does not make the page vanish: the update is called
     * and its own refusal is shown, then the list. The rule is UpdateRole's, not repeated here.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        $role = $this->getRecord();

        if ($role->is_builtin) {
            try {
                (new UpdateRole)(auth()->user(), $role, $role->name, $role->powers());
            } catch (AccessRefused|AuthorizationException $e) {
                RoleResource::refusal($e);
                $this->redirect(RoleResource::getUrl('index'));

                return;
            }
        }
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['powers'] = array_map(fn ($p) => $p->value, $this->getRecord()->powers());

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return (new UpdateRole)(auth()->user(), $record, $data['name'], $data['powers'] ?? []);
        } catch (AccessRefused|AuthorizationException $e) {
            RoleResource::refusal($e);
            $this->halt();
        }
    }
}

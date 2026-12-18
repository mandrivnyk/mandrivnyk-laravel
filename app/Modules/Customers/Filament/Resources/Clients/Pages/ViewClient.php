<?php

namespace App\Modules\Customers\Filament\Resources\Clients\Pages;

use App\Models\User;
use App\Modules\Customers\Claim\ClaimRevocation;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\AccountClientLink;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Read-only by construction (P-61): the card changes no data of the client. One header action stands apart (P-426):
 * taking back the claim that gave this client's history to an account. It touches no client row and no order; it
 * removes the links the claim made and marks the claim, so the undo is as visible as the claim was.
 */
class ViewClient extends ViewRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('revokeClaim')
                ->label(fn () => __('Скасувати привласнення'))
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('Акаунт перестане бачити замовлення, які йому віддало це привласнення (усі рядки цього номера, що ним віддані). Клієнти й замовлення не змінюються. Скасування запишеться; сам акаунт не зможе привласнити номер знову, але менеджер може повернути скасоване на сторінці «Заявки на історію».'))
                ->visible(fn (): bool => $this->activeClaim() !== null && Gate::allows('revokeClaim', $this->getRecord()))
                ->action(function (): void {
                    $claim = $this->activeClaim();
                    $user = auth()->user();
                    abort_unless($claim !== null && $user instanceof User && Gate::allows('revokeClaim', $this->getRecord()), 403);
                    ClaimRevocation::revoke($claim, $user);
                    Notification::make()->title(__('Привласнення скасовано'))->success()->send();
                }),
        ];
    }

    /** The claim whose links hold this client now, or null when the client is linked by nobody's claim. */
    private function activeClaim(): ?AccountClaim
    {
        $claimId = AccountClientLink::query()->where('client_id', $this->getRecord()->getKey())->whereNotNull('claim_id')->value('claim_id');

        return $claimId === null ? null : AccountClaim::query()->whereNull('revoked_at')->find($claimId);
    }

    /** Everything the card reads is loaded here, once: queries do not grow with orders. */
    protected function resolveRecord(int|string $key): Model
    {
        return parent::resolveRecord($key)->load([
            'legacyLinks' => fn ($query) => $query->orderBy('source')->orderBy('legacy_contact_id'),
            'orders' => fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id'),
        ]);
    }
}

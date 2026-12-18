<?php

namespace App\Modules\Customers\Filament\Resources\Clients\Pages;

use App\Models\User;
use App\Modules\Customers\Claim\ClaimClosures;
use App\Modules\Customers\Claim\ClaimDecision;
use App\Modules\Customers\Claim\ClaimReopening;
use App\Modules\Customers\Claim\ClaimRevocation;
use App\Modules\Customers\Claim\PhoneGroupClass;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * P-431: ONE list of the claims that wait for a person, instead of a search through the cards of clients. For each: who asked,
 * which number, what the class of the number is, what the person named, every row on the number with its orders, and two
 * answers: hand over the rows the manager names, or refuse. Reading the list is the Clients power (`viewAny`); the two answers
 * are `ClientPolicy::revokeClaim`, the same ability that takes a claim back (the hand-over is undone by it, so it weighs no more,
 * and no ninth power or new ability is added). Asked on the press, not only hidden.
 *
 * P-432: the same page also shows what used to be found only on the card of a client one already knew to look for, in three
 * sections: the claims that wait; the numbers SHUT for an account (three wrong facts, or the limit of numbers: no claim exists
 * for them, so the list of claims never held them) with the manager's "open"; and what was handed over AUTOMATICALLY or taken
 * back, with "take back" / "put back". All three answers are `revokeClaim`, asked on the press, and none needs a client row
 * on the number (a number nobody rented from is shut too, and the manager must be able to open it).
 */
class ClaimsAwaiting extends Page
{
    protected static string $resource = ClientResource::class;

    protected string $view = 'filament.customers.claims-awaiting';

    public function getTitle(): string|Htmlable
    {
        return __('Заявки на історію');
    }

    public function getBreadcrumb(): string
    {
        return __('Заявки на історію');
    }

    /** @return list<array<string, mixed>> */
    public function cases(): array
    {
        return AccountClaim::query()->awaiting()->with('account')->orderBy('id')->get()->map(function (AccountClaim $claim): array {
            $rows = ClaimDecision::rows($claim);
            $class = $claim->class === null ? null : PhoneGroupClass::from($claim->class);

            return [
                'claim' => $claim, 'rows' => $rows, 'class' => $class,
                'orders_on_number' => array_sum(array_column($rows, 'orders')),
                'rows_with_orders' => count(array_filter($rows, fn (array $r): bool => $r['orders'] > 0)),
                'can_hand' => array_filter($rows, fn (array $r): bool => $r['state'] === ClaimDecision::FREE) !== [],
            ];
        })->all();
    }

    /** @return list<array<string, mixed>> the numbers shut for an account ({@see ClaimClosures::all()}) */
    public function closures(): array
    {
        return ClaimClosures::all();
    }

    /** @return Collection<int, AccountClaim> what was handed over without a person, and what was taken back */
    public function automatic(): Collection
    {
        return AccountClaim::query()
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('rows_given', '>', 0)->whereNull('resolved_at'))->orWhereNotNull('revoked_at'))
            ->with(['account', 'revokedBy', 'reinstatements.user'])->orderByDesc('id')->get();
    }

    public function openNumberAction(): Action
    {
        return Action::make('openNumber')
            ->label(fn () => __('Відчинити номер'))
            ->requiresConfirmation()
            ->modalHeading(__('Відчинити номер для акаунта'))
            ->modalDescription(__('Лічильник хибних фактів за цим номером починається знову: ще три спроби, межа та сама. Для номера понад межу номерів акаунт зможе вказати саме цей номер. Слід лишиться: хто, коли, для якого акаунта й номера.'))
            ->action(function (array $arguments): void {
                $user = $this->manager();
                $account = CustomerAccount::query()->findOrFail((int) ($arguments['account'] ?? 0));
                $done = ClaimReopening::openNumber($account, (string) ($arguments['key'] ?? ''), $user);
                Notification::make()->{$done ? 'success' : 'warning'}()->title($done ? __('Номер відчинено') : __('Номер уже не замкнений'))->send();
            });
    }

    public function reinstateAction(): Action
    {
        return Action::make('reinstate')
            ->label(fn () => __('Повернути'))
            ->requiresConfirmation()
            ->modalHeading(__('Повернути скасоване привласнення'))
            ->modalDescription(__('Акаунт знову побачить рівно ті рядки, які скасування зняло. Якщо їх не можна визначити напевно, нічого не повертається.'))
            ->action(function (array $arguments): void {
                $user = $this->manager();
                $claim = AccountClaim::query()->findOrFail((int) ($arguments['claim'] ?? 0));
                try {
                    $done = ClaimReopening::reinstate($claim, $user);
                } catch (\DomainException $e) {
                    Notification::make()->danger()->title(__($e->getMessage()))->send();

                    return;
                }
                Notification::make()->{$done ? 'success' : 'warning'}()->title($done ? __('Привласнення повернуто') : __('Привласнення не було скасоване'))->send();
            });
    }

    public function cancelClaimAction(): Action
    {
        return Action::make('cancelClaim')
            ->label(fn () => __('Скасувати привласнення'))
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Акаунт перестане бачити замовлення, які йому віддало це привласнення. Клієнти й замовлення не змінюються. Скасування можна повернути.'))
            ->action(function (array $arguments): void {
                $user = $this->manager();
                $done = ClaimRevocation::revoke(AccountClaim::query()->findOrFail((int) ($arguments['claim'] ?? 0)), $user);
                Notification::make()->{$done ? 'success' : 'warning'}()->title($done ? __('Привласнення скасовано') : __('Уже скасовано'))->send();
            });
    }

    /** P-432: the ability is asked of a stand-in client (the policy ignores which one): a shut number may have no client row at all. */
    private function manager(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && Gate::allows('revokeClaim', new Client), 403);

        return $user;
    }

    public function handAction(): Action
    {
        return Action::make('hand')
            ->label(fn () => __('Віддати'))
            ->modalHeading(__('Віддати рядки акаунту'))
            ->modalDescription(__('Віддаються ті самі привʼязки, що й автоматично; «Скасувати привласнення» на картці клієнта зніме їх разом з іншими. Рядок персоналу віддати не можна.'))
            ->schema(fn (array $arguments): array => [
                CheckboxList::make('clients')->label(fn () => __('Які рядки віддати'))->required()->options($this->freeRows($arguments)),
                Textarea::make('reason')->label(fn () => __('Чому'))->required()->maxLength(1000),
            ])
            ->action(function (array $data, array $arguments): void {
                $claim = $this->claim($arguments);
                try {
                    $done = ClaimDecision::hand($claim, $this->actor($claim), array_map('intval', (array) ($data['clients'] ?? [])), (string) ($data['reason'] ?? ''));
                } catch (\DomainException $e) {
                    Notification::make()->danger()->title(__($e->getMessage()))->send();

                    return;
                }
                Notification::make()->{$done ? 'success' : 'warning'}()->title($done ? __('Віддано') : __('Заявку вже розглянуто'))->send();
            });
    }

    public function refuseAction(): Action
    {
        return Action::make('refuse')
            ->label(fn () => __('Відмовити'))
            ->color('danger')
            ->modalHeading(__('Відмовити в заявці'))
            ->modalDescription(__('Нічого більше за цією заявкою не віддається. Акаунт побачить, що менеджер відмовив; причину бачить лише персонал.'))
            ->schema([Textarea::make('reason')->label(fn () => __('Чому'))->required()->maxLength(1000)])
            ->action(function (array $data, array $arguments): void {
                $claim = $this->claim($arguments);
                try {
                    $done = ClaimDecision::refuse($claim, $this->actor($claim), (string) ($data['reason'] ?? ''));
                } catch (\DomainException $e) {
                    Notification::make()->danger()->title(__($e->getMessage()))->send();

                    return;
                }
                Notification::make()->{$done ? 'success' : 'warning'}()->title($done ? __('Відмовлено') : __('Заявку вже розглянуто'))->send();
            });
    }

    /** @return array<int, string> */
    private function freeRows(array $arguments): array
    {
        $options = [];
        foreach (ClaimDecision::rows($this->claim($arguments)) as $row) {
            if ($row['state'] === ClaimDecision::FREE) {
                $options[$row['id']] = ($row['name'] ?: __('без імені')).', '.__('замовлень: :n', ['n' => $row['orders']]).' (№ '.implode(', ', $row['numbers']).')';
            }
        }

        return $options;
    }

    private function claim(array $arguments): AccountClaim
    {
        $claim = AccountClaim::query()->findOrFail((int) ($arguments['claim'] ?? 0));
        $this->actor($claim);

        return $claim;
    }

    /** The ability is asked on a client row of the claim's number (the policy takes a client); no row, no right. */
    private function actor(AccountClaim $claim): User
    {
        $user = auth()->user();
        $client = Client::query()->where('phone_key', $claim->phone_key)->first();
        abort_unless($user instanceof User && $client !== null && Gate::allows('revokeClaim', $client), 403);

        return $user;
    }
}

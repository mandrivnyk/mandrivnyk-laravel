<?php

namespace App\Modules\Customers\Filament\Resources\Clients\Pages;

use App\Models\User;
use App\Modules\Customers\Claim\ClaimDecision;
use App\Modules\Customers\Claim\PhoneGroupClass;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\Client;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\Gate;

/**
 * P-431: ONE list of the claims that wait for a person, instead of a search through the cards of clients. For each: who asked,
 * which number, what the class of the number is, what the person named, every row on the number with its orders, and two
 * answers: hand over the rows the manager names, or refuse. Reading the list is the Clients power (`viewAny`); the two answers
 * are `ClientPolicy::revokeClaim`, the same ability that takes a claim back (the hand-over is undone by it, so it weighs no more,
 * and no ninth power or new ability is added). Asked on the press, not only hidden.
 */
class ClaimsAwaiting extends Page
{
    protected static string $resource = ClientResource::class;

    protected string $view = 'filament.customers.claims-awaiting';

    protected static ?string $title = 'Заявки на історію, що чекають';

    public function getBreadcrumb(): string
    {
        return 'Заявки, що чекають';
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

    public function handAction(): Action
    {
        return Action::make('hand')
            ->label('Віддати')
            ->modalHeading('Віддати рядки акаунту')
            ->modalDescription('Віддаються ті самі привʼязки, що й автоматично; «Скасувати привласнення» на картці клієнта зніме їх разом з іншими. Рядок персоналу віддати не можна.')
            ->schema(fn (array $arguments): array => [
                CheckboxList::make('clients')->label('Які рядки віддати')->required()->options($this->freeRows($arguments)),
                Textarea::make('reason')->label('Чому')->required()->maxLength(1000),
            ])
            ->action(function (array $data, array $arguments): void {
                $claim = $this->claim($arguments);
                try {
                    $done = ClaimDecision::hand($claim, $this->actor($claim), array_map('intval', (array) ($data['clients'] ?? [])), (string) ($data['reason'] ?? ''));
                } catch (\DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }
                Notification::make()->{$done ? 'success' : 'warning'}()->title($done ? 'Віддано' : 'Заявку вже розглянуто')->send();
            });
    }

    public function refuseAction(): Action
    {
        return Action::make('refuse')
            ->label('Відмовити')
            ->color('danger')
            ->modalHeading('Відмовити в заявці')
            ->modalDescription('Нічого більше за цією заявкою не віддається. Акаунт побачить, що менеджер відмовив; причину бачить лише персонал.')
            ->schema([Textarea::make('reason')->label('Чому')->required()->maxLength(1000)])
            ->action(function (array $data, array $arguments): void {
                $claim = $this->claim($arguments);
                try {
                    $done = ClaimDecision::refuse($claim, $this->actor($claim), (string) ($data['reason'] ?? ''));
                } catch (\DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }
                Notification::make()->{$done ? 'success' : 'warning'}()->title($done ? 'Відмовлено' : 'Заявку вже розглянуто')->send();
            });
    }

    /** @return array<int, string> */
    private function freeRows(array $arguments): array
    {
        $options = [];
        foreach (ClaimDecision::rows($this->claim($arguments)) as $row) {
            if ($row['state'] === ClaimDecision::FREE) {
                $options[$row['id']] = ($row['name'] ?: 'без імені').', замовлень: '.$row['orders'].' (№ '.implode(', ', $row['numbers']).')';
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

{{--
    P-426: block "Привласнення історії". `$claims` are the claims made on THIS client's number (phone_key): who named the
    number, what the rule of P-422 decided, how much was given and how much kept back, and whether a manager took it back.
    A claim that handed nothing over is here too: it is the manager's request. Styling: the card's own fi-clients-* classes.
--}}
@php
    use App\Modules\Customers\Models\AccountClaim;
    use App\Modules\Rental\ShopTime;
@endphp

@if ($claims->isEmpty())
    <p class="fi-clients-muted" data-client-claims-empty>За цим номером ніхто не привласнював історію.</p>
@else
    <table class="fi-clients-table adm-rows" data-client-claims>
        <thead>
            <tr><th>Коли</th><th>Акаунт</th><th>Клас номера</th><th>Віддано</th><th>Не віддано</th><th>Стан</th></tr>
        </thead>
        <tbody>
            @foreach ($claims as $claim)
                <tr data-claim="{{ $claim->id }}">
                    <td>{{ ShopTime::format($claim->created_at) }}</td>
                    <td>{{ $claim->account->name }}, {{ $claim->account->email }}</td>
                    <td>{{ $claim->class ?? 'один рядок на номері' }}</td>
                    <td>{{ $claim->rows_given }} рядків, {{ $claim->orders_given }} замовлень</td>
                    <td>{{ $claim->rows_withheld }} рядків, {{ $claim->orders_withheld }} замовлень</td>
                    <td>
                        @if ($claim->isRevoked())
                            скасовано {{ ShopTime::format($claim->revoked_at) }}, {{ $claim->revokedBy?->name ?? 'з оболонки сервера' }}
                        @elseif ($claim->outcome === AccountClaim::REFERRED)
                            нічого не віддано, чекає на менеджера
                        @elseif ($claim->outcome === AccountClaim::PARTIAL)
                            віддано частину, решта чекає на менеджера
                        @else
                            віддано
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

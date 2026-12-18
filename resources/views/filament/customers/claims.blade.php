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
    <p class="fi-clients-muted" data-client-claims-empty>{{ __('За цим номером ніхто не привласнював історію.') }}</p>
@else
    <table class="fi-clients-table adm-rows" data-client-claims>
        <thead>
            <tr><th>{{ __('Коли') }}</th><th>{{ __('Акаунт') }}</th><th>{{ __('Клас номера') }}</th><th>{{ __('Віддано') }}</th><th>{{ __('Не віддано') }}</th><th>{{ __('Стан') }}</th></tr>
        </thead>
        <tbody>
            @foreach ($claims as $claim)
                <tr data-claim="{{ $claim->id }}">
                    <td>{{ ShopTime::format($claim->created_at) }}</td>
                    <td>{{ $claim->account->name }}, {{ $claim->account->email }}</td>
                    <td>{{ $claim->class ?? __('один рядок на номері') }}</td>
                    <td>{{ __(':rows рядків, :orders замовлень', ['rows' => $claim->rows_given, 'orders' => $claim->orders_given]) }}</td>
                    <td>{{ __(':rows рядків, :orders замовлень', ['rows' => $claim->rows_withheld, 'orders' => $claim->orders_withheld]) }}</td>
                    <td>
                        @if ($claim->isRevoked())
                            {{ __('скасовано :at, :who', ['at' => ShopTime::format($claim->revoked_at), 'who' => $claim->revokedBy?->name ?? __('з оболонки сервера')]) }}
                        @elseif ($claim->isResolved())
                            {{-- P-431 --}}
                            @if ($claim->resolution === AccountClaim::REFUSED)
                                {{ __('менеджер відмовив :at, :who: :reason', ['at' => ShopTime::format($claim->resolved_at), 'who' => $claim->resolvedBy?->name ?? '—', 'reason' => $claim->resolution_reason]) }}
                            @else
                                {{ __('менеджер віддав :count рядків :at, :who: :reason', ['count' => count($claim->resolved_clients ?? []), 'at' => ShopTime::format($claim->resolved_at), 'who' => $claim->resolvedBy?->name ?? '—', 'reason' => $claim->resolution_reason]) }}
                            @endif
                        @elseif ($claim->outcome === AccountClaim::REFERRED)
                            {{ __('нічого не віддано, чекає на менеджера') }}
                        @elseif ($claim->outcome === AccountClaim::PARTIAL)
                            {{ __('віддано частину, решта чекає на менеджера') }}
                        @else
                            {{ __('віддано') }}
                        @endif
                        @foreach ($claim->reinstatements as $back)
                            <br>{{ __('раніше скасовано :was, повернуто :back, :who', ['was' => $back->was_revoked_at ? ShopTime::format($back->was_revoked_at) : '—', 'back' => ShopTime::format($back->created_at), 'who' => $back->user?->name ?? '—']) }}
                        @endforeach
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

{{-- P-430: refused attempts on this number (the fact did not match, the number was locked, the account was over its numbers). The typed values are not kept. --}}
@if (isset($attempts) && $attempts->isNotEmpty())
    <p class="fi-clients-muted" data-client-attempts-title>{{ __('Невдалі спроби привласнити історію за цим номером:') }}</p>
    <table class="fi-clients-table adm-rows" data-client-attempts>
        <thead>
            <tr><th>{{ __('Акаунт') }}</th><th>{{ __('Хибний факт') }}</th><th>{{ __('Номер закрито') }}</th><th>{{ __('Понад межу номерів') }}</th><th>{{ __('Остання спроба') }}</th></tr>
        </thead>
        <tbody>
            @foreach ($attempts as $row)
                <tr data-attempt-account="{{ $row->account->id }}">
                    <td>{{ $row->account->name }}, {{ $row->account->email }}</td>
                    <td>{{ $row->wrong }}</td>
                    <td>{{ $row->locked }}</td>
                    <td>{{ $row->over_limit }}</td>
                    <td>{{ ShopTime::format($row->last) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

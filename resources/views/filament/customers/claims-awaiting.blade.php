{{--
    P-431: the one list of claims that wait for a person. Variables come from ClaimsAwaiting::cases(). Each claim shows who
    asked, the number's class and rule, what the person named, every row on the number (and why a row cannot be handed over),
    and the two answers. Styling: the card's own fi-clients-* classes. No comments inside attributes.
--}}
@php
    use App\Modules\Customers\Claim\ClaimDecision;
    use App\Modules\Rental\ShopTime;

    $why = [
        ClaimDecision::STAFF => 'рядок персоналу, не віддається нікому',
        ClaimDecision::ELSEWHERE => 'уже належить іншому акаунту',
        ClaimDecision::GIVEN => 'уже віддано цьому акаунту',
        ClaimDecision::EMPTY => 'без замовлень',
        ClaimDecision::FREE => 'можна віддати',
    ];
    $cases = $this->cases();
@endphp

<x-filament-panels::page>
    @if ($cases === [])
        <p class="fi-clients-muted" data-claims-awaiting-empty>Заявок, що чекають на людину, немає.</p>
    @else
        <p class="fi-clients-muted" data-claims-awaiting-count="{{ count($cases) }}">Чекають на рішення: {{ count($cases) }}.</p>
        @foreach ($cases as $case)
            @php($claim = $case['claim'])
            <section data-awaiting-claim="{{ $claim->id }}">
                <h3>{{ $claim->account->name }}, {{ $claim->account->email }} &mdash; номер …{{ substr($claim->phone_key, -3) }}</h3>
                <p>
                    Заявка від {{ ShopTime::format($claim->created_at) }}.
                    Клас номера: {{ $case['class']?->label() ?? 'один рядок на номері' }}.
                    Назване імʼя: {{ $claim->name_given ?? 'не називало' }}.
                </p>
                @if ($case['class'] !== null)
                    <p class="fi-clients-muted">{{ $case['class']->rule() }}</p>
                @endif
                <p>
                    На номері {{ count($case['rows']) }} рядків, з замовленнями {{ $case['rows_with_orders'] }}, замовлень {{ $case['orders_on_number'] }}.
                    Уже віддано: {{ $claim->rows_given }} рядків, {{ $claim->orders_given }} замовлень.
                    Не віддано: {{ $claim->rows_withheld }} рядків, {{ $claim->orders_withheld }} замовлень.
                </p>
                <table class="fi-clients-table adm-rows">
                    <thead><tr><th>Рядок</th><th>Імʼя</th><th>Пошта</th><th>Замовлення</th><th>Стан</th></tr></thead>
                    <tbody>
                        @foreach ($case['rows'] as $row)
                            <tr data-row="{{ $row['id'] }}" data-row-state="{{ $row['state'] }}">
                                <td>{{ $row['id'] }}</td>
                                <td>{{ $row['name'] ?? '—' }}</td>
                                <td>{{ $row['email'] ?? '—' }}</td>
                                <td>{{ $row['orders'] }}@if ($row['numbers'] !== []) (№ {{ implode(', ', $row['numbers']) }})@endif</td>
                                <td>{{ $why[$row['state']] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p>
                    @if ($case['can_hand'])
                        <button type="button" class="fi-btn" data-hand wire:click="mountAction('hand', { claim: {{ $claim->id }} })">Віддати</button>
                    @endif
                    <button type="button" class="fi-btn" data-refuse wire:click="mountAction('refuse', { claim: {{ $claim->id }} })">Відмовити</button>
                </p>
            </section>
        @endforeach
    @endif

</x-filament-panels::page>

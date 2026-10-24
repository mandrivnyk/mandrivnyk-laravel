{{--
    P-431: the one list of claims that wait for a person. P-432: plus the numbers shut for an account and what was handed over without a person. Variables come from ClaimsAwaiting::cases(). Each claim shows who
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
    $closures = $this->closures();
    $automatic = $this->automatic();
@endphp

<x-filament-panels::page>
    <h2 class="adm-clients-section-title" data-section="awaiting">Чекають на рішення</h2>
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

    <h2 class="adm-clients-section-title" data-section="closed">Номери, закриті для акаунта</h2>
    <p class="fi-clients-muted">Три хибні факти за одним номером, або акаунт уже назвав три різні номери. Заявки за таким номером немає, тому в переліку вище його не було. Людина тим часом може вважати, що її історії в нас немає.</p>
    @if ($closures === [])
        <p class="fi-clients-muted" data-closures-empty>Закритих номерів немає.</p>
    @else
        <table class="fi-clients-table adm-rows" data-closures="{{ count($closures) }}">
            <thead><tr><th>Акаунт</th><th>Номер</th><th>Що сталося</th><th>Остання спроба</th><th>Відчинявся</th><th></th></tr></thead>
            <tbody>
                @foreach ($closures as $closure)
                    <tr data-closure-account="{{ $closure['account']->id }}" data-closure-state="{{ $closure['state'] }}">
                        <td>{{ $closure['account']->name }}, {{ $closure['account']->email }}</td>
                        <td>{{ $closure['phone_key'] }}<br>рядків клієнтів: {{ $closure['client_rows'] }}</td>
                        <td>{{ $closure['state'] === 'locked' ? 'номер замкнено: три хибні факти' : 'вичерпано межу: понад три різні номери' }}@if ($closure['wrong'] > 0) (хибних: {{ $closure['wrong'] }})@endif</td>
                        <td>{{ $closure['last_at'] ? ShopTime::format($closure['last_at']) : '—' }}</td>
                        <td>
                            @if ($closure['openings'] > 0)
                                {{ $closure['openings'] }} р., востаннє {{ ShopTime::format($closure['last_opening']->created_at) }}, {{ $closure['last_opening']->user?->name ?? '—' }}
                            @else
                                ні
                            @endif
                        </td>
                        <td><button type="button" class="fi-btn" data-open-number wire:click="mountAction('openNumber', { account: {{ $closure['account']->id }}, key: '{{ $closure['phone_key'] }}' })">Відчинити номер</button></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2 class="adm-clients-section-title" data-section="automatic">Віддане автоматично й скасоване</h2>
    <p class="fi-clients-muted">Усе, що система віддала сама (без людини), і все, що менеджер скасував. Скасоване можна повернути.</p>
    @if ($automatic->isEmpty())
        <p class="fi-clients-muted" data-automatic-empty>Нічого.</p>
    @else
        <table class="fi-clients-table adm-rows" data-automatic="{{ $automatic->count() }}">
            <thead><tr><th>Коли</th><th>Акаунт</th><th>Номер</th><th>Віддано</th><th>Стан</th><th></th></tr></thead>
            <tbody>
                @foreach ($automatic as $claim)
                    <tr data-automatic-claim="{{ $claim->id }}" data-automatic-state="{{ $claim->isRevoked() ? 'revoked' : 'given' }}">
                        <td>{{ ShopTime::format($claim->created_at) }}</td>
                        <td>{{ $claim->account->name }}, {{ $claim->account->email }}</td>
                        <td>{{ $claim->phone_key }}</td>
                        <td>{{ $claim->rows_given }} рядків, {{ $claim->orders_given }} замовлень</td>
                        <td>
                            @if ($claim->isRevoked())
                                скасовано {{ ShopTime::format($claim->revoked_at) }}, {{ $claim->revokedBy?->name ?? 'з оболонки сервера' }}
                            @else
                                віддано автоматично
                            @endif
                            @foreach ($claim->reinstatements as $back)
                                <br>раніше скасовано {{ $back->was_revoked_at ? ShopTime::format($back->was_revoked_at) : '—' }}, повернуто {{ ShopTime::format($back->created_at) }}, {{ $back->user?->name ?? '—' }}
                            @endforeach
                        </td>
                        <td>
                            @if ($claim->isRevoked())
                                <button type="button" class="fi-btn" data-reinstate wire:click="mountAction('reinstate', { claim: {{ $claim->id }} })">Повернути</button>
                            @else
                                <button type="button" class="fi-btn" data-cancel-claim wire:click="mountAction('cancelClaim', { claim: {{ $claim->id }} })">Скасувати привласнення</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

</x-filament-panels::page>

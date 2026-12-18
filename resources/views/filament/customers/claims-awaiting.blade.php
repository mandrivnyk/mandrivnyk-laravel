{{--
    P-431: the one list of claims that wait for a person. P-432: plus the numbers shut for an account and what was handed over without a person. Variables come from ClaimsAwaiting::cases(). Each claim shows who
    asked, the number's class and rule, what the person named, every row on the number (and why a row cannot be handed over),
    and the two answers. Styling: the card's own fi-clients-* classes. No comments inside attributes.
--}}
@php
    use App\Modules\Customers\Claim\ClaimDecision;
    use App\Modules\Rental\ShopTime;

    $why = [
        ClaimDecision::STAFF => __('рядок персоналу, не віддається нікому'),
        ClaimDecision::ELSEWHERE => __('уже належить іншому акаунту'),
        ClaimDecision::GIVEN => __('уже віддано цьому акаунту'),
        ClaimDecision::EMPTY => __('без замовлень'),
        ClaimDecision::FREE => __('можна віддати'),
    ];
    $cases = $this->cases();
    $closures = $this->closures();
    $automatic = $this->automatic();
@endphp

<x-filament-panels::page>
    <h2 class="adm-clients-section-title" data-section="awaiting">{{ __('Чекають на рішення') }}</h2>
    @if ($cases === [])
        <p class="fi-clients-muted" data-claims-awaiting-empty>{{ __('Заявок, що чекають на людину, немає.') }}</p>
    @else
        <p class="fi-clients-muted" data-claims-awaiting-count="{{ count($cases) }}">{{ __('Чекають на рішення: :count.', ['count' => count($cases)]) }}</p>
        @foreach ($cases as $case)
            @php($claim = $case['claim'])
            <section data-awaiting-claim="{{ $claim->id }}">
                <h3>{{ $claim->account->name }}, {{ $claim->account->email }} &mdash; {{ __('номер …:tail', ['tail' => substr($claim->phone_key, -3)]) }}</h3>
                <p>
                    {{ __('Заявка від :at.', ['at' => ShopTime::format($claim->created_at)]) }}
                    {{ __('Клас номера: :class.', ['class' => ($case['class'] === null ? null : __($case['class']->label())) ?? __('один рядок на номері')]) }}
                    {{ __('Назване імʼя: :name.', ['name' => $claim->name_given ?? __('не називало')]) }}
                </p>
                @if ($case['class'] !== null)
                    <p class="fi-clients-muted">{{ __($case['class']->rule()) }}</p>
                @endif
                <p>
                    {{ __('На номері :rows рядків, з замовленнями :with, замовлень :orders.', ['rows' => count($case['rows']), 'with' => $case['rows_with_orders'], 'orders' => $case['orders_on_number']]) }}
                    {{ __('Уже віддано: :rows рядків, :orders замовлень.', ['rows' => $claim->rows_given, 'orders' => $claim->orders_given]) }}
                    {{ __('Не віддано: :rows рядків, :orders замовлень.', ['rows' => $claim->rows_withheld, 'orders' => $claim->orders_withheld]) }}
                </p>
                <table class="fi-clients-table adm-rows">
                    <thead><tr><th>{{ __('Рядок') }}</th><th>{{ __('Імʼя') }}</th><th>{{ __('Пошта') }}</th><th>{{ __('Замовлення') }}</th><th>{{ __('Стан') }}</th></tr></thead>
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
                        <button type="button" class="fi-btn" data-hand wire:click="mountAction('hand', { claim: {{ $claim->id }} })">{{ __('Віддати') }}</button>
                    @endif
                    <button type="button" class="fi-btn" data-refuse wire:click="mountAction('refuse', { claim: {{ $claim->id }} })">{{ __('Відмовити') }}</button>
                </p>
            </section>
        @endforeach
    @endif

    <h2 class="adm-clients-section-title" data-section="closed">{{ __('Номери, закриті для акаунта') }}</h2>
    <p class="fi-clients-muted">{{ __('Три хибні факти за одним номером, або акаунт уже назвав три різні номери. Заявки за таким номером немає, тому в переліку вище його не було. Людина тим часом може вважати, що її історії в нас немає.') }}</p>
    @if ($closures === [])
        <p class="fi-clients-muted" data-closures-empty>{{ __('Закритих номерів немає.') }}</p>
    @else
        <table class="fi-clients-table adm-rows" data-closures="{{ count($closures) }}">
            <thead><tr><th>{{ __('Акаунт') }}</th><th>{{ __('Номер') }}</th><th>{{ __('Що сталося') }}</th><th>{{ __('Остання спроба') }}</th><th>{{ __('Відчинявся') }}</th><th></th></tr></thead>
            <tbody>
                @foreach ($closures as $closure)
                    <tr data-closure-account="{{ $closure['account']->id }}" data-closure-state="{{ $closure['state'] }}">
                        <td>{{ $closure['account']->name }}, {{ $closure['account']->email }}</td>
                        <td>{{ $closure['phone_key'] }}<br>{{ __('рядків клієнтів: :count', ['count' => $closure['client_rows']]) }}</td>
                        <td>{{ $closure['state'] === 'locked' ? __('номер замкнено: три хибні факти') : __('вичерпано межу: понад три різні номери') }}@if ($closure['wrong'] > 0) {{ __('(хибних: :count)', ['count' => $closure['wrong']]) }}@endif</td>
                        <td>{{ $closure['last_at'] ? ShopTime::format($closure['last_at']) : '—' }}</td>
                        <td>
                            @if ($closure['openings'] > 0)
                                {{ __(':count р., востаннє :at, :who', ['count' => $closure['openings'], 'at' => ShopTime::format($closure['last_opening']->created_at), 'who' => $closure['last_opening']->user?->name ?? '—']) }}
                            @else
                                {{ __('ні') }}
                            @endif
                        </td>
                        <td><button type="button" class="fi-btn" data-open-number wire:click="mountAction('openNumber', { account: {{ $closure['account']->id }}, key: '{{ $closure['phone_key'] }}' })">{{ __('Відчинити номер') }}</button></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2 class="adm-clients-section-title" data-section="automatic">{{ __('Віддане автоматично й скасоване') }}</h2>
    <p class="fi-clients-muted">{{ __('Усе, що система віддала сама (без людини), і все, що менеджер скасував. Скасоване можна повернути.') }}</p>
    @if ($automatic->isEmpty())
        <p class="fi-clients-muted" data-automatic-empty>{{ __('Нічого.') }}</p>
    @else
        <table class="fi-clients-table adm-rows" data-automatic="{{ $automatic->count() }}">
            <thead><tr><th>{{ __('Коли') }}</th><th>{{ __('Акаунт') }}</th><th>{{ __('Номер') }}</th><th>{{ __('Віддано') }}</th><th>{{ __('Стан') }}</th><th></th></tr></thead>
            <tbody>
                @foreach ($automatic as $claim)
                    <tr data-automatic-claim="{{ $claim->id }}" data-automatic-state="{{ $claim->isRevoked() ? 'revoked' : 'given' }}">
                        <td>{{ ShopTime::format($claim->created_at) }}</td>
                        <td>{{ $claim->account->name }}, {{ $claim->account->email }}</td>
                        <td>{{ $claim->phone_key }}</td>
                        <td>{{ __(':rows рядків, :orders замовлень', ['rows' => $claim->rows_given, 'orders' => $claim->orders_given]) }}</td>
                        <td>
                            @if ($claim->isRevoked())
                                {{ __('скасовано :at, :who', ['at' => ShopTime::format($claim->revoked_at), 'who' => $claim->revokedBy?->name ?? __('з оболонки сервера')]) }}
                            @else
                                {{ __('віддано автоматично') }}
                            @endif
                            @foreach ($claim->reinstatements as $back)
                                <br>{{ __('раніше скасовано :was, повернуто :back, :who', ['was' => $back->was_revoked_at ? ShopTime::format($back->was_revoked_at) : '—', 'back' => ShopTime::format($back->created_at), 'who' => $back->user?->name ?? '—']) }}
                            @endforeach
                        </td>
                        <td>
                            @if ($claim->isRevoked())
                                <button type="button" class="fi-btn" data-reinstate wire:click="mountAction('reinstate', { claim: {{ $claim->id }} })">{{ __('Повернути') }}</button>
                            @else
                                <button type="button" class="fi-btn" data-cancel-claim wire:click="mountAction('cancelClaim', { claim: {{ $claim->id }} })">{{ __('Скасувати привласнення') }}</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

</x-filament-panels::page>

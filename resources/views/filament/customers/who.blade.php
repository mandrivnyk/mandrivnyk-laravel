{{--
    docs/tasks/P-61-clients-admin.md: block "Хто". `$client` arrives loaded.
    A missing value is emptiness (muted note), not a dash and not a guess.
    Styling: fi-clients-* in resources/css/filament/customers/client-card.css.
--}}
@php
    use App\Modules\Customers\Filament\ClientCardPresenter as P;

    $address = P::address($client);
@endphp

<dl class="fi-clients-facts">
    <div><dt>Імʼя</dt><dd>{{ $client->name }}</dd></div>
    <div><dt>Телефон</dt><dd>{{ $client->phone }}</dd></div>
    <div><dt>Адреса</dt><dd>@if ($address !== ''){{ $address }}@else<span class="fi-clients-muted">адреси немає</span>@endif</dd></div>
    @if (filled($client->np_branch))
        <div><dt>Відділення Нової Пошти</dt><dd>{{ $client->np_branch }}</dd></div>
    @endif
    @if (filled($client->comment))
        <div><dt>Коментар</dt><dd>{{ $client->comment }}</dd></div>
    @endif
</dl>

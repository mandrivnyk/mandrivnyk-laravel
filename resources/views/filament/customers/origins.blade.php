{{--
    docs/tasks/P-61-clients-admin.md: block "Звідки". A glued client has two
    rows in client_legacy_links and both are shown.
--}}
@php
    use App\Modules\Customers\Filament\ClientCardPresenter as P;
@endphp

@if ($client->legacyLinks->isEmpty())
    <p class="fi-clients-muted">{{ __('Походження не записано.') }}</p>
@else
    <p class="fi-clients-origins">{{ P::origins($client->legacyLinks) }}</p>
    @if ($client->legacyLinks->count() > 1)
        <p class="fi-clients-muted">{{ __('Склеєно з кількох контактів легасі.') }}</p>
    @endif
@endif

{{-- P-604: a cart somebody shared, before it touches the visitor's own. Variables: $lines (CartSnapshotPage),
     $code (the set, as it travelled), $cartUrl. Nothing here is priced and nothing is asked of the park
     (ADR 0010): the list is only so the visitor recognises the set a friend sent. --}}
@extends('sites.prokat.layouts.app', ['title' => __('sites.cart.shared_title'), 'noindex' => true])

@section('content')
    <h1>{{ __('sites.cart.shared_h1') }}</h1>

    @if ($lines === [])
        <p class="cart__empty">{{ __('sites.cart.shared_nothing') }}</p>
    @else
        <ul class="cart__shared">
            @foreach ($lines as $line)
                <li>
                    <span class="cart__name">{{ $line['name'] }}</span>
                    @if ($line['period'])
                        <span class="hint">{{ $line['period'] }}@if ($line['quantity'] > 1), {{ __('sites.cart.quantity') }}: {{ $line['quantity'] }}@endif</span>
                    @endif
                </li>
            @endforeach
        </ul>

        {{-- Two answers, and the card's own rule (ADR 0040): the one that is filled is the one that keeps
             what the visitor already has. Replacing is the quiet one, because it throws something away. --}}
        <form method="post" action="{{ $cartUrl }}shared/" class="cart__shared-ways">
            @csrf
            <input type="hidden" name="code" value="{{ $code }}">
            <button type="submit" name="mode" value="merge" class="cart__checkout-button">{{ __('sites.cart.shared_merge') }}</button>
            <button type="submit" name="mode" value="replace" class="cart__remove">{{ __('sites.cart.shared_replace') }}</button>
        </form>
    @endif

    <p><a href="{{ $cartUrl }}">{{ __('sites.cart.shared_mine') }}</a></p>
@endsection

{{-- P-423: one field of the account forms. Variables: $name, $type, $label, $value (optional), $auto (optional autocomplete), $problems. --}}
<p class="checkout__field">
    <label for="account-{{ $name }}">{{ $label }}</label>
    <input type="{{ $type }}" id="account-{{ $name }}" name="{{ $name }}" @if (isset($value) && $type !== 'password') value="{{ $value }}" @endif maxlength="255" @isset($auto) autocomplete="{{ $auto }}" @endisset required>
    @isset($problems[$name])<span class="checkout__error" role="alert">{{ __('account.errors.'.$problems[$name]) }}</span>@endisset
</p>

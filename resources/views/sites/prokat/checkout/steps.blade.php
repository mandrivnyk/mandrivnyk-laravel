{{-- P-342: the three steps of the checkout, the current one marked. Variable: $step (contacts, delivery, confirm). --}}
<ol class="checkout__steps">
    @foreach (['contacts', 'delivery', 'confirm'] as $name)
        <li class="checkout__step {{ $name === $step ? 'checkout__step--current' : '' }}" @if ($name === $step) aria-current="step" @endif>{{ __('sites.checkout.steps.'.$name) }}</li>
    @endforeach
</ol>

{{-- P-376: the buyer's letter. Fed by CustomerLetter alone: no number, nothing about the park. --}}
<!DOCTYPE html>
<html lang="{{ $locale }}">
<body>
<p>{{ __('order_mail.greeting', ['name' => $name], $locale) }}</p>
<p>{{ __('order_mail.'.$moment.'.intro', [], $locale) }}</p>
@if ($lines !== [])
<p><strong>{{ __('order_mail.lines', [], $locale) }}</strong></p>
<ul>
@foreach ($lines as $line)
<li>{{ __('order_mail.line', ['name' => $line['name'], 'quantity' => $line['quantity'], 'span' => $line['span']], $locale) }}</li>
@endforeach
</ul>
@endif
@if ($delivery !== null)
<p><strong>{{ __('order_mail.delivery_heading', [], $locale) }}</strong><br>{{ $delivery }}</p>
@endif
<p>{{ __('order_mail.'.$moment.'.next', [], $locale) }}</p>
<p>{{ __('order_mail.signature', [], $locale) }}</p>
</body>
</html>

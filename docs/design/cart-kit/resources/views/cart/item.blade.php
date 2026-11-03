<article class="mc-item" data-item data-id="{{ $item['id'] }}" data-type="{{ $item['type'] }}" data-price="{{ $item['price_minor'] }}" data-deposit-cash="{{ $item['deposit_cash_minor'] ?? 0 }}" data-deposit-document="{{ $item['deposit_document_minor'] ?? 0 }}">
    <div class="mc-product">
        <input class="mc-selection" type="checkbox" name="selected[]" value="{{ $item['id'] }}" data-select @checked($item['selected']) aria-label="Вибрати {{ $item['name'] }}">
        <img class="mc-photo" src="{{ $item['image'] }}" alt="{{ $item['name'] }}" width="140" height="110">
        <div class="mc-product-info"><h3>{{ $item['name'] }}</h3><p>{{ $item['variant'] }}</p></div>
        <button class="mc-remove mc-icon" type="button" data-remove aria-label="Видалити {{ $item['name'] }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg></button>
    </div>
    @if($item['type'] === 'rental')
    <div class="mc-dates"><dl><div><dt>Берете:</dt><dd>{{ $item['start_label'] }}</dd></div><div><dt>Повертаєте:</dt><dd>{{ $item['end_label'] }}</dd></div></dl><div><b>{{ $item['days'] }} днів</b>@if(!empty($item['edit_url']))<a href="{{ $item['edit_url'] }}">Змінити</a>@endif</div></div>
    @endif
    <div class="mc-price-row"><span><b>{{ number_format($item['price_minor'] / 100, 0, ',', ' ') }} грн</b><small> / шт.{{ $item['type'] === 'rental' ? ' за період' : '' }}</small></span><div class="mc-stepper"><button type="button" data-step="-1" aria-label="Зменшити кількість">−</button><input type="number" name="quantities[{{ $item['id'] }}]" value="{{ $item['quantity'] }}" min="1" max="{{ $item['max_quantity'] }}" step="1" inputmode="numeric" data-quantity aria-label="Кількість {{ $item['name'] }}"><button type="button" data-step="1" aria-label="Збільшити кількість">+</button></div></div>
    <div class="mc-line-total"><span>Разом:</span><strong data-line-total>—</strong></div>
</article>

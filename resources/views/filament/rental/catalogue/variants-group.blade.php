{{--
    One state group ("б/в" or "нові") of the P-18 variants block — see
    variants.blade.php for where `$variants` comes from and what is already
    eager-loaded. `$title` and `$emptyText` are plain strings the parent
    passes in.
--}}
@php
    $disk = \Illuminate\Support\Facades\Storage::disk('public');
@endphp

<div class="fi-rental-catalogue-variants__group">
    <h3 class="fi-rental-catalogue-variants__group-title">
        {{ $title }}
        <span class="fi-rental-catalogue-variants__group-count">({{ $variants->count() }})</span>
    </h3>

    @if ($variants->isEmpty())
        {{-- Card's four states, "Лише б/в" / "Лише нові, б/в немає": the
             other group's absence is said in words, not just an omitted
             table. --}}
        <p class="fi-rental-catalogue-variants__group-empty">{{ $emptyText }}</p>
    @else
        <table class="fi-rental-catalogue-variants__table">
            <thead>
                <tr>
                    <th class="fi-rental-catalogue-variants__cell--name">Варіант</th>
                    <th>Артикул</th>
                    <th>Штрихкод</th>
                    <th class="fi-rental-catalogue-variants__cell--number">Ціна</th>
                    <th>Доступність</th>
                    <th>У постачальника</th>
                    <th>Зображення</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($variants as $variant)
                    @php
                        $name = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::displayName($variant);
                        $images = $variant->displayImages();
                        $stocks = $variant->supplierStocks;
                    @endphp
                    <tr>
                        <td class="fi-rental-catalogue-variants__cell--name">{{ $name ?? '—' }}</td>
                        <td>{{ $variant->article ?? '—' }}</td>
                        <td>{{ $variant->barcode ?? '—' }}</td>
                        <td class="fi-rental-catalogue-variants__cell--number">
                            {{ $variant->price !== null ? number_format((float) $variant->price, 2, ',', ' ').' грн' : '—' }}
                        </td>
                        <td>
                            <span class="fi-rental-catalogue-variants__badge {{ $variant->is_available ? 'fi-rental-catalogue-variants__badge--available' : 'fi-rental-catalogue-variants__badge--unavailable' }}">
                                {{ $variant->is_available ? 'Доступний' : 'Недоступний' }}
                            </span>
                        </td>
                        <td>
                            @if ($stocks->isEmpty())
                                <span class="fi-rental-catalogue-variants__muted">даних немає</span>
                            @else
                                <ul class="fi-rental-catalogue-variants__stocks">
                                    @foreach ($stocks as $stock)
                                        <li>{{ $stock->supplier?->name ?? '—' }}: {{ $stock->quantity }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </td>
                        <td>
                            @if ($images->isEmpty())
                                <span class="fi-rental-catalogue-variants__muted">немає</span>
                            @else
                                <div class="fi-rental-catalogue-variants__thumbs">
                                    @foreach ($images as $image)
                                        <img
                                            src="{{ $disk->url($image->path) }}"
                                            alt="{{ trim(($name ?? '').' '.($image->original_filename ?? '')) }}"
                                            class="fi-rental-catalogue-variants__thumb"
                                            loading="lazy"
                                        >
                                    @endforeach
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>

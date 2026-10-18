{{-- P-306: a product page. Variables: $jsonLd (P-315, App\Modules\Sites\Seo\CatalogueJsonLd: the page's structured-data blocks), $name, $metaTitle and $metaDescription (P-314, App\Modules\Sites\Seo\PageMeta), $images (CatalogueImage, in data order), $price
     (whole hryvnias or null: ADR 0023), $variants (state, name, article, price), $attributes
     (type, rows), $tags, $tariff (tiers, next, after, or null), $summary (P-334: plain text or null) and $description (html or null, own language only). A block with nothing to show is
     not printed. Nothing here may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $metaTitle, 'description' => $metaDescription])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

@section('content')
    <h1>{{ $name }}</h1>

    @if ($images->isNotEmpty())
        <ul class="gallery">
            @foreach ($images as $image)
                <li><x-catalogue.picture :image="$image" :alt="$name" :eager="$loop->first" /></li>
            @endforeach
        </ul>
    @endif

    @if ($price !== null)
        <p class="price">{{ __('sites.category.price') }}: {{ number_format($price, 0, '', ' ') }} {{ __('sites.category.currency') }}</p>
    @endif

    @if ($tags !== [])
        <p class="tags">{{ __('sites.product.tags') }}: {{ implode(', ', $tags) }}</p>
    @endif

    @if ($summary !== null)
        <p class="product-summary">{{ $summary }}</p>
    @endif

    @if ($description !== null)
        <div class="product-description">{!! $description !!}</div>
    @endif

    @if ($tariff !== null)
        <section class="tariff">
            <h2>{{ __('sites.product.tariff') }}</h2>
            <table>
                <tbody>
                    @foreach ($tariff['tiers'] as $tier)
                        <tr>
                            <th scope="row">{{ trans_choice('sites.product.days', $tier['day'], ['count' => $tier['day']]) }}</th>
                            <td>{{ number_format($tier['price'], 0, '', ' ') }} {{ __('sites.category.currency') }}</td>
                        </tr>
                    @endforeach
                    @if ($tariff['next'] !== null)
                        <tr>
                            <th scope="row">{{ __('sites.product.next_day') }}</th>
                            <td>{{ number_format($tariff['next'], 0, '', ' ') }} {{ __('sites.category.currency') }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </section>
    @endif

    @if ($variants !== [])
        <section class="variants">
            <h2>{{ __('sites.product.variants') }}</h2>
            <table>
                <thead>
                    <tr>
                        <th>{{ __('sites.product.state') }}</th>
                        <th>{{ __('sites.product.variant') }}</th>
                        <th>{{ __('sites.product.article') }}</th>
                        <th>{{ __('sites.category.price') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($variants as $variant)
                        <tr>
                            <td>{{ __('sites.product.state_'.$variant['state']) }}</td>
                            <td>{{ $variant['name'] ?? '—' }}</td>
                            <td>{{ $variant['article'] ?? '—' }}</td>
                            <td>{{ $variant['price'] === null ? '—' : number_format($variant['price'], 0, '', ' ').' '.__('sites.category.currency') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if ($attributes['rows'] !== [])
        <section class="attributes">
            <h2>{{ __('sites.product.attributes') }}</h2>
            @if ($attributes['type'] !== null)
                <p class="product-type">{{ __('sites.product.type') }}: {{ $attributes['type'] }}</p>
            @endif
            <table>
                <tbody>
                    @foreach ($attributes['rows'] as $row)
                        <tr>
                            <th scope="row">{{ $row['name'] }}</th>
                            <td>
                                <ul>
                                    @foreach ($row['entries'] as $entry)
                                        <li class="attribute-value">
                                            <span class="value-text">{{ $entry['text'] }}</span>
                                            @if ($entry['variant'] !== null)
                                                <small class="variant-only">({{ __('sites.product.variant_only') }}: {{ implode(', ', array_filter([__('sites.product.state_'.$entry['variant']['state']), $entry['variant']['name'], $entry['variant']['article'] === null ? null : __('sites.product.article_short').' '.$entry['variant']['article']])) }})</small>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @elseif ($attributes['type'] !== null)
        <p class="product-type">{{ __('sites.product.type') }}: {{ $attributes['type'] }}</p>
    @endif
@endsection

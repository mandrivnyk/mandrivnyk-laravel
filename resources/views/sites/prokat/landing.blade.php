{{-- P-321: an intent landing (legacy step 18). Variables: $kind (hike, terms or groups), $heading (the
     page's only h1: the SQL `name`), $texts (the page's lang block), $kits (hike, groups: priced kits),
     $table and $sample (terms: the priced table of eight models), $links (addresses). Every amount comes
     from the tariffs, through IntentLandingKits: this file holds no price. Nothing here may touch
     the park's stock or bookings (ADR 0010). The page is in no menu. --}}
@extends('sites.prokat.layouts.app', ['title' => $title, 'description' => $description])

@php
    $currency = __('sites.category.currency');
    $pickup = config('sites.landings.pickup');
    $shopPhone = \App\Modules\Rental\Settings\ShopPhone::current();
    $phone = [...config('sites.landings.phone'), 'display' => $shopPhone->display, 'e164' => $shopPhone->e164];
    $fill = static fn (string $text, array $replace = []): string => strtr($text, collect($replace)->mapWithKeys(fn ($value, $key) => [':'.$key => e($value)])->all());
    $money = static fn (int $amount): string => number_format($amount, 0, ',', ' ');
    $terms = __('landings.terms');
@endphp

@push('head')
    <script type="application/ld+json">
{!! \App\Modules\Sites\Seo\OrganizationJsonLd::json(request()->getSchemeAndHttpHost()) !!}
    </script>
@endpush

@section('content')
    <h1>{{ $heading }}</h1>

    <section class="seo-landing seo-landing--intro" aria-labelledby="seo-il-lead">
        <h2 id="seo-il-lead">{{ $texts['lead_title'] }}</h2>
        <p class="seo-landing__lead">{{ $texts['lead'] }}</p>
        <ul class="seo-landing__facts">
            @foreach ($texts['facts'] as [$fact, $detail])
                <li><strong>{{ $fact }}</strong><span>{!! $fill($detail, ['pickup' => $pickup ? __('landings.pickup.delivery') : '']) !!}</span></li>
            @endforeach
        </ul>
    </section>

    @if ($kind === 'terms')
        @if ($sample)
            <p>{!! $fill($texts['sample'], [
                'href' => $sample['url'], 'name' => $sample['name'],
                'weekend' => $sample['prices'][2], 'three' => $sample['prices'][3], 'week' => $sample['prices'][7], 'day' => (int) round($sample['prices'][7] / 7),
            ]) !!}</p>
        @endif
        <h2 class="seo-landing-catalog-title">{{ $texts['catalog_title'] }}</h2>
        @if (! $table['complete'])
            <p class="seo-kit__unavailable" role="alert">{{ __('landings.table.unavailable') }}</p>
        @endif
        <div class="seo-hub__scroll">
            <table class="seo-hub__table seo-hub__table--wide">
                <thead><tr>
                    <th scope="col">{{ __('landings.table.gear') }}</th>
                    @foreach (__('landings.table.columns') as $column)
                        <th scope="col">{{ $column }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @foreach ($table['products'] as $row)
                        <tr>
                            <th scope="row"><a href="{{ $row['url'] }}">{{ $row['name'] }}</a></th>
                            @foreach ([1, 2, 3, 5, 7, 14] as $day)
                                <td>{{ $row['prices'][$day] }}</td>
                            @endforeach
                            <td>{{ round($row['prices'][7] / 7) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="seo-kit__footnote">{!! $fill(__('landings.table.footnote'), ['hike' => $links['hike']]) !!}</p>
    @else
        <h2 class="seo-landing-catalog-title">{{ $texts['catalog_title'] }}</h2>
        <div class="seo-landing__grid seo-kit">
            @foreach ($kits as $kit)
                <article class="seo-landing__card seo-kit__card">
                    <h3>{{ $kit['title'] }}</h3>
                    <p>{{ $kit['note'] }}</p>
                    @if (! $kit['complete'])
                        <p class="seo-kit__unavailable" role="alert">{{ __('landings.kit.unavailable') }}</p>
                    @else
                        <ul class="seo-kit__items">
                            @foreach ($kit['products'] as $item)
                                <li><a href="{{ $item['url'] }}">{{ $item['name'] }}</a>@if ($item['quantity'] > 1) × {{ $item['quantity'] }}@endif</li>
                            @endforeach
                        </ul>
                        <ul class="prokat-hub-offer__prices">
                            @foreach ($terms as $days => $label)
                                <li><span>{{ $label }}</span><strong>{{ $money($kit['totals'][$days]) }} {{ $currency }}</strong></li>
                            @endforeach
                        </ul>
                        <p class="seo-kit__deposit">{{ $fill(__('landings.kit.deposit'), ['sum' => $money($kit['deposit'])]) }}</p>
                    @endif
                </article>
            @endforeach
        </div>
        <p class="seo-kit__footnote">{!! $fill(__('landings.kit.footnote'), ['groups' => $kind === 'groups' ? __('landings.kit.footnote_groups') : '']) !!}</p>
    @endif

    @if ($kind === 'hike')
        <section class="seo-landing seo-landing--support" aria-labelledby="seo-il-prepare">
            <h2 id="seo-il-prepare">{{ $texts['prepare_title'] }}</h2>
            <div class="seo-landing__grid">
                @foreach ($texts['prepare'] as [$heading3, $body])
                    <div class="seo-landing__card"><h3>{{ $heading3 }}</h3><p>{!! $fill($body, \Illuminate\Support\Arr::only($links, ['bags', 'backpacks', 'autumn', 'winter', 'catalogue'])) !!}</p></div>
                @endforeach
            </div>
        </section>
    @endif

    @if ($kind === 'groups')
        <section class="seo-landing seo-landing--support" aria-labelledby="seo-il-steps">
            <h2 id="seo-il-steps">{{ $texts['steps_title'] }}</h2>
            <div class="seo-landing__grid">
                @foreach ($texts['steps'] as [$step, $body])
                    <div class="seo-landing__card"><h3>{{ $step }}</h3><p>{!! $fill($body, ['pickup' => $pickup ? __('landings.pickup.order') : '']) !!}</p></div>
                @endforeach
            </div>
        </section>
    @endif

    <section class="seo-landing seo-hub-faq" aria-labelledby="seo-il-faq">
        <h2 id="seo-il-faq">{{ __('landings.faq.title') }}</h2>
        @foreach ($texts['faq'] as [$question, $answer])
            <details><summary>{{ $question }}</summary><p>{!! $fill($answer, ['rules' => $links['rules']]) !!}</p></details>
        @endforeach
        <details><summary>{{ __('landings.faq.book')[0] }}</summary><p>{{ $fill(__('landings.faq.book')[1], ['phone' => $phone['display']]) }}</p></details>
    </section>

    <section class="seo-landing seo-landing__expert" aria-labelledby="seo-il-contact">
        <div>
            <h2 id="seo-il-contact">{{ __('landings.contact.title') }}</h2>
            <p>{{ __('landings.contact.text') }}</p>
            <p class="seo-landing__links">
                @foreach (__('landings.contact.links') as $key => $label)
                    <a href="{{ $links[$key] }}">{{ $label }}</a>
                @endforeach
            </p>
        </div>
        <div class="seo-landing__contact"><span>{{ __('landings.contact.phone') }}</span><a href="tel:{{ $phone['e164'] }}">{{ $phone['display'] }}</a><span><a href="viber://chat?number={{ $phone['viber'] }}">Viber</a> · <a href="{{ $phone['telegram'] }}" target="_blank" rel="noopener">Telegram</a></span></div>
    </section>
@endsection

{{-- P-335: one text block of a category page. $block comes from CategorySeo::for(): kind intro, support, faq, compare (P-480) or
     decision, every string already escaped and its links made (so it is printed raw). Markup is ours; the
     class names are the ones public/css/storefront-catalogue.css has from the landings (P-321, moved there by P-657). No word of a text here. --}}
@switch ($block['kind'])
    @case ('intro')
        <section class="seo-landing seo-landing--intro" aria-labelledby="seo-intro-title">
            <h2 id="seo-intro-title">{{ $block['title'] }}</h2>
            <div class="seo-landing__lead">
                @foreach ($block['lead'] as $paragraph)
                    <p>{!! $paragraph !!}</p>
                @endforeach
            </div>
            <ul class="seo-landing__facts"@if ($block['factsLabel']) aria-label="{{ $block['factsLabel'] }}"@endif>
                @foreach ($block['facts'] as [$fact, $detail])
                    <li><strong>{{ $fact }}</strong><span>{{ $detail }}</span></li>
                @endforeach
            </ul>
            <div class="seo-landing__actions">
                @foreach ($block['actions'] as [$label, $href])
                    <a class="btn {{ $loop->first ? 'btn-primary' : 'btn-default' }}" href="{{ $href }}">{{ $label }}</a>
                @endforeach
            </div>
        </section>
        @break

    @case ('support')
        <section class="seo-landing seo-landing--support" aria-labelledby="seo-support-title">
            <h2 id="seo-support-title">{{ $block['title'] }}</h2>
            <div class="seo-landing__grid">
                @foreach ($block['cards'] as [$heading, $text])
                    <article class="seo-landing__card">
                        <h3>{{ $heading }}</h3>
                        <p>{{ $text }}</p>
                    </article>
                @endforeach
            </div>
            <aside class="seo-landing__expert">
                <div>
                    <h2>{{ $block['expert']['title'] }}</h2>
                    <p>{{ $block['expert']['text'] }}</p>
                </div>
                <div class="seo-landing__contact">
                    <span>{{ $block['expert']['contact'] }}</span>
                    <a href="{{ $block['phone']['href'] }}">{{ $block['phone']['display'] }}</a>
                </div>
            </aside>
            <nav class="seo-landing__links" aria-label="{{ $block['linksLabel'] }}">
                @foreach ($block['links'] as [$label, $href])
                    <a href="{{ $href }}">{{ $label }}</a>
                @endforeach
            </nav>
        </section>
        @break

    @case ('faq')
        <section class="seo-landing seo-hub-faq" aria-labelledby="seo-faq-title">
            <h2 id="seo-faq-title">{{ $block['title'] }}</h2>
            @foreach ($block['items'] as [$question, $answer])
                <details>
                    <summary>{!! $question !!}</summary>
                    <p>{!! $answer !!}</p>
                </details>
            @endforeach
        </section>
        @break

    @case ('compare')
        <section class="seo-landing" aria-labelledby="seo-compare-title">
            <h2 id="seo-compare-title">{{ $block['title'] }}</h2>
            <p>{{ $block['text'] }}</p>
            <div class="seo-hub__scroll">
                <table class="seo-hub__table">
                    <thead><tr>
                        @foreach ($block['head'] as $cell)
                            <th scope="col">{{ $cell }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($block['rows'] as $row)
                            <tr>
                                @foreach ($block['columns'] as $column)
                                    @if ($column === 'name')
                                        <th scope="row"><a href="{{ $row['url'] }}">{{ $row['name'] }}</a></th>
                                    @elseif ($column === 'weekend')
                                        <td>{{ $row['weekend'] === '' ? $block['empty'] : strtr($block['weekendFrom'], [':price' => $row['weekend']]) }}</td>
                                    @else
                                        <td>{{ $row[$column] === '' ? $block['empty'] : $row[$column] }}</td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
        @break

    @case ('decision')
        <section class="seo-landing" aria-labelledby="seo-decision-title">
            <h2 id="seo-decision-title">{{ $block['title'] }}</h2>
            <p>{{ $block['text'] }}</p>
            <div class="seo-hub__scroll">
                <table class="seo-hub__table seo-hub__table--decision">
                    <thead><tr>
                        @foreach ($block['head'] as $cell)
                            <th scope="col">{{ $cell }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($block['rows'] as [$condition, $take, $why])
                            <tr><th scope="row">{!! $condition !!}</th><td>{!! $take !!}</td><td>{!! $why !!}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
        @break
@endswitch

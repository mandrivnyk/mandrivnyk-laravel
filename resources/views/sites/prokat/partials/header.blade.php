<header>
    <a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale()) }}">{{ __('sites.brand') }}</a>
    @include('sites.prokat.partials.menu')
    <nav aria-label="language">
        @foreach ($switch as $locale => $href)
            @if ($locale === app()->getLocale())
                <span>{{ __('sites.language.'.$locale) }}</span>
            @else
                <a href="{{ $href }}" hreflang="{{ $locale }}">{{ __('sites.language.'.$locale) }}</a>
            @endif
        @endforeach
    </nav>
</header>

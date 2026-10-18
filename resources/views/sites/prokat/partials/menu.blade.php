<nav aria-label="menu">
    <ul>
        <li><a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale()) }}">{{ __('sites.menu.home') }}</a></li>
        <li><a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'cart') }}">{{ __('sites.cart.link') }}</a></li>
    </ul>
</nav>

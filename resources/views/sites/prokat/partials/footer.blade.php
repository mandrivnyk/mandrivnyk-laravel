{{-- P-584: the footer as the live site writes it - two columns and one line under them, instead of the single row we had.
     The column of pages is the SAME set as the strip above the header (P-583, InfoPages): one list, so the two cannot
     drift apart, and on a phone - where the strip is hidden - this is where those links stay reachable.
     The contacts are the shop's own settings, not numbers typed in here: the phone through ShopContacts (P-421, the
     header's own source) and the address from `sender_email`, which is the address the shop writes from.
     What the live footer has and this does not, both on purpose: its «ГРАФІК РОБОТИ» stands over an EMPTY block (the
     hours are commented out in the legacy template, so nothing is shown there either), and its language switch would be
     a second one on the same screen - the header has the one (P-583 took the same decision for the strip). --}}
@php($infoPages = \App\Modules\Sites\Support\InfoPages::links(app()->getLocale()))
@php($shop = \App\Modules\Sites\Support\ShopContacts::current())
@php($email = trim((string) \App\Modules\Rental\Models\RentalShopSetting::current()->sender_email))
<footer>
    <div class="footer-columns">
        @if ($infoPages !== [])
            <nav class="footer-pages" aria-label="{{ __('sites.footer.pages') }}">
                <h2>{{ __('sites.footer.pages') }}</h2>
                <ul>
                    @foreach ($infoPages as $page)
                        <li><a href="{{ $page['url'] }}">{{ $page['name'] }}</a></li>
                    @endforeach
                </ul>
            </nav>
        @endif
        <div class="footer-contacts">
            <h2>{{ __('sites.footer.contacts') }}</h2>
            <ul>
                <li><a href="tel:{{ $shop['e164'] }}">{{ $shop['display'] }}</a></li>
                @if ($email !== '')
                    <li><a href="mailto:{{ $email }}">{{ $email }}</a></li>
                @endif
                <li><a href="{{ config('sites.prokat.google_reviews') }}" target="_blank" rel="noopener">{{ __('sites.footer.reviews') }}</a></li>
            </ul>
        </div>
    </div>
    <p class="footer-bottom">
        {{ __('sites.footer.copyright', ['year' => \App\Modules\Rental\ShopTime::today()->year]) }}
        {{ __('sites.footer.seo') }}
        <span class="footer-developer">{{ __('sites.footer.developer') }}</span>
    </p>
</footer>

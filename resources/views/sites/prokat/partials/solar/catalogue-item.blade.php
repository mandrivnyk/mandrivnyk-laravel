{{-- P-620: one entry of the side catalogue in the SOLAR theme. $item: name, url, current, open, children.

     The shape is the storefront's own (P-600) and not the kit's: the NAME is a link BESIDE the `<details>`,
     never inside its `<summary>`. A control within a summary gives the row two meanings at once, and
     Chrome's own Issues panel said so seven times on one page. The sign opens the sub-sections and does
     nothing else; the kit draws the name inside the summary, which would put that warning back and say the
     name twice over. --}}
{{-- P-620 (the owner's review of 04.11): the catalogue says the SHORT name of a section where the shop has
     typed one («Намети» for «Прокат наметів»), because his mockup's tree is short names and ours was a column
     of «Прокат …». It is a word of the shop, typed in the admin, not a prefix cut off the full name: «Прокат
     наметів» without its first word is «наметів», which is not what anybody calls them. Where none is typed
     the full name stands, and everywhere else on the site - the bar, the breadcrumbs, the heading - the full
     name stands whatever is typed here. --}}
@php($label = $item['short'] ?? $item['name'])
{{-- P-643 (the owner, 08.11): a picture he UPLOADED for this section wins over the built-in glyph, and the
     two are separate fields on purpose - emptying the upload hands the section back to its glyph. Decoration
     either way: `alt=""` and `aria-hidden`, because the name beside it carries the meaning. --}}
{{-- P-632 (the owner, 07.11): the sign of the section, where the shop has chosen one in the admin. It is
     DECORATION - `aria-hidden` - and the name beside it carries the meaning; a reader who hears the page
     hears exactly what it heard before. Where none is chosen nothing is printed at all, so the row keeps
     the shape it has had since P-620 and the `+` of a branch stays where it was. --}}
{{-- P-632 (the owner's second review, 07.11): the sign and the name are wrapped in a row of their own.
     The highlight of the CURRENT section is a coral pill, and a pill on the `<li>` bled over the whole of an
     open branch - the `<li>` of a branch holds its children too, so «Намети» came out as a coral block with
     «1-м», «2-м» and the rest inside it. The pill belongs to the ROW, and the row is now a thing that can
     carry it. A stylesheet alone could not do this: giving the children a background of their own leaves
     coral showing in every gap between them. --}}
@if ($item['children'] === [])
    <li><span class="ct-row">@if (! empty($item['iconImage']))<img class="ct-icon" src="{{ $item['iconImage'] }}" alt="" aria-hidden="true" width="20" height="20"> @elseif (! empty($item['icon']))<svg class="ct-icon" aria-hidden="true"><use href="{{ $item['icon'] }}"></use></svg> @endif<a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page" class="ct-active"' : '' !!}>{{ $label }}</a></span></li>
@else
    {{-- P-620 (the owner's review of 05.11): the sign that opens a branch stands ON the row of its name, at
         the right end of it. It used to be an EMPTY `<summary>`, which the browser draws as its own default
         marker - a bare disclosure triangle on a line of its own, above the name. The name is still not
         inside the summary (P-600: a link within a summary gives the row two meanings and Chrome's Issues
         panel says so), so the two are laid side by side by the stylesheet instead: `.ct-branch` is the
         block, `.ct-row` inside it is the line of the name, the summary is pulled onto that line's right
         end, and the sign is this span - a `+` that turns into a cross when the branch is open, the same
         sign the FAQ of this theme uses. --}}
    <li class="ct-branch">
        <span class="ct-row">@if (! empty($item['iconImage']))<img class="ct-icon" src="{{ $item['iconImage'] }}" alt="" aria-hidden="true" width="20" height="20"> @elseif (! empty($item['icon']))<svg class="ct-icon" aria-hidden="true"><use href="{{ $item['icon'] }}"></use></svg> @endif<a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page" class="ct-active"' : '' !!}>{{ $label }}</a></span>
        <details{!! $item['open'] ? ' open' : '' !!}>
            <summary aria-label="{{ __('sites.nav.unfold', ['name' => $label]) }}"><span class="ct-sign" aria-hidden="true">+</span></summary>
            <ul class="ct-subnav">
                @foreach ($item['children'] as $child)
                    @include('sites.prokat.partials.solar.catalogue-item', ['item' => $child])
                @endforeach
            </ul>
        </details>
    </li>
@endif

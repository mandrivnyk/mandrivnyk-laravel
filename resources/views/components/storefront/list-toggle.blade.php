{{-- P-591/592: THE one button that puts a thing on a guest list or takes it off - «у вибране», «до порівняння».
     One component, on the product page and on every card of a listing, so the two cannot drift apart.

     :list    - 'favourites' or 'compare' (the name GuestLists::LISTS knows)
     :product - the product's id; legacy names a thing on a list by its id and so do we
     :active  - whether it is on the list ALREADY, where the server can know it (it reads the same cookie)

     Printed `hidden` and shown by public/js/guest-lists.js: the cookie can only be written in the browser, so
     without the script there is nothing here that could work, and a button that does nothing is worse than none.
     `aria-pressed` is the state - a reader hears «натиснуто», not a colour. --}}
@props(['list', 'product', 'active' => false])
<button type="button" class="list-toggle{{ $active ? ' is-active' : '' }}" data-list-toggle="{{ $list }}" data-product="{{ $product }}"
        aria-pressed="{{ $active ? 'true' : 'false' }}"
        aria-label="{{ __('sites.lists.'.$list.'.toggle') }}"
        title="{{ __('sites.lists.'.$list.'.toggle') }}" hidden>{{ __('sites.bar.'.$list) }}</button>

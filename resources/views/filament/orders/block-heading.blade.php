{{--
    P-254: the ONE title of a block of the order card. The title, then the facts the block is read by, each a
    direct child of the row (`$slot`, built by the block's own heading view). Blocks: order-heading (the
    status and the steps of the ladder, P-240), client-heading, deposit-heading. Nothing else draws a
    block title.
    The grip is not here: it is the icon of the Section (P-252), so nothing in this row starts a drag.
    The row wraps BETWEEN the facts; the title is the first item and never leaves the grip.
    The root class: the order's title keeps `adm-ord-heading` (P-240 pins it by exact class); the other two blocks
    wear `adm-ord-blockhead`. One template, one CSS rule for both (a selector list), the class is only a name.
    Styling: resources/css/filament/orders/order-card.css (ADR 0019).
--}}
<span class="{{ $block === 'order' ? 'adm-ord-heading' : 'adm-ord-blockhead' }}" data-block-heading="{{ $block }}">
    <span class="adm-ord-heading__number" data-heading-title{!! $block === 'order' ? ' data-order-heading-number' : '' !!}>{{ $title }}</span>
    {{ $slot }}
</span>

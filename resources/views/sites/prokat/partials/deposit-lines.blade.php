{{-- P-477: THE one place that writes a deposit on a list - a row of a category (`product-row`) and a tile (`product-card`: the home page,
     the sliders, the cart's suggestions, a search, a tag) include this and nothing else prints it.
     P-492: the words are now the storefront's ONE deposit text (x-storefront.deposit, fed by DepositText), so a list says exactly what a
     product page, a cart and a checkout say. The three-line shape P-477 asked for stays - as `deposit--lines`, which breaks the parts in
     CSS; the words moved from "- вод. посв." to production's own "АБО вод. посв.", which is the one thing P-492 changes here:
         Застава: 5 900 грн
         АБО вод. посв. + 2 950 грн
         АБО закорд. паспорт (біом.) + 2 950 грн
     $prices: CardPrices::of (+ deposit_part, which this view no longer needs - the component asks DepositLine itself). --}}
<x-storefront.deposit :sum="$prices['deposit']" lines />

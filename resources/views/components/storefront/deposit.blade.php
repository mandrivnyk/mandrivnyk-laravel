{{-- P-492: THE one place the storefront prints a deposit. Fed by DepositText and nothing else: no second
     number_format, no second share, no second wording.

     :sum   - the deposit in hryvnias; the share and the documents come from the shop's current rule
     :line  - an explicit {total, part, documents} instead, for a RECORDED order, which keeps the percent
              it was taken under and must not be re-derived from today's settings
     only="sum" - a cell of a table of bare numbers (the price table, a cart row): the same format, no phrase
     lines  - the list shape of P-477: the parts stand under the sum instead of flowing after it. The break
              lives in CSS, never in a <br>: a wide strip keeps one line, which is what P-492 asks for.

     No deposit at all means no output (P-478). --}}
@props(['sum' => null, 'line' => null, 'only' => null, 'lines' => false, 'label' => null])
@php($text = $line !== null ? \App\Modules\Sites\Catalogue\DepositText::of($line) : \App\Modules\Sites\Catalogue\DepositText::forSum($sum))
@if ($text !== null)
@if ($only === 'sum'){{ $text['sum'] }}@else
<p {{ $attributes->class(['deposit', 'deposit--lines' => $lines]) }}>{{ $label ?? __('sites.deposit.label') }}: <span class="deposit__sum">{{ $text['sum'] }}</span>@foreach ($text['parts'] as $part) <span class="deposit__part">{{ $part['or'] }} <span class="deposit__name">{{ $part['name'] }}</span> + {{ $part['money'] }}</span>@endforeach</p>
@endif
@endif

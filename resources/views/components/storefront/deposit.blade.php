{{-- P-492: THE one place the storefront prints a deposit. Fed by DepositText and nothing else: no second
     number_format, no second share, no second wording.

     :sum   - the deposit in hryvnias; the share and the documents come from the shop's current rule
     :line  - an explicit {total, part, documents} instead, for a RECORDED order, which keeps the percent
              it was taken under and must not be re-derived from today's settings
     only="sum" - a cell of a table of bare numbers (the price table, a cart row): the same format, no phrase
     lines  - the list shape of P-477: the parts stand under the sum instead of flowing after it. The break
              lives in CSS, never in a <br>: a wide strip keeps one line, which is what P-492 asks for.
     terms  - P-629 (the owner, 06.11): the address of the rules, as a link at the END OF THE SAME LINE. It
              is a prop and not a thing the caller puts after the component, because the component owns the
              `<p>`: outside it the link would start a line of its own, which is the defect he named.

     script - the calculator's plate (P-508): the same markup, plus the two nodes its script writes the answer
              into. The words still come from the server; the script inserts them and glues nothing.

     No deposit at all means no output (P-478). --}}
@props(['sum' => null, 'line' => null, 'only' => null, 'lines' => false, 'label' => null, 'script' => false, 'terms' => null, 'termsLabel' => null])
@php($text = $line !== null ? \App\Modules\Sites\Catalogue\DepositText::of($line) : \App\Modules\Sites\Catalogue\DepositText::forSum($sum))
@if ($text !== null)
@if ($only === 'sum'){{ $text['sum'] }}@else
@if ($script)
{{-- P-508: the calculator's plate - the label half-bold, and the two nodes the script writes the answer into. The
     words are the same words; only these two attributes and the <strong> are added, so every other surface keeps
     the markup P-492 measured. --}}
<p {{ $attributes->class(['deposit']) }}><strong>{{ $label ?? __('sites.deposit.label') }}:</strong> <span class="deposit__sum" data-calculator-deposit>{{ $text['sum'] }}</span> <span class="deposit__parts" data-calculator-deposit-docs>@foreach ($text['parts'] as $part)<span class="deposit__part">{{ $part['or'] }} <span class="deposit__name">{{ $part['name'] }}</span> + {{ $part['money'] }}</span> @endforeach</span></p>
@else
<p {{ $attributes->class(['deposit', 'deposit--lines' => $lines]) }}>{{ $label ?? __('sites.deposit.label') }}: <span class="deposit__sum">{{ $text['sum'] }}</span>@foreach ($text['parts'] as $part) <span class="deposit__part">{{ $part['or'] }} <span class="deposit__name">{{ $part['name'] }}</span> + {{ $part['money'] }}</span>@endforeach@isset($terms) <a class="deposit-terms" href="{{ $terms }}">{{ $termsLabel ?? __('sites.solar.terms') }}</a>@endisset</p>
@endif
@endif
@endif

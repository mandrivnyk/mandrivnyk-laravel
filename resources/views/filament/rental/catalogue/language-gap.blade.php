{{-- P-547: the sentence is VariantLanguageGap::productSentence(); empty when the product has no used rows. --}}
@if ($sentence !== '')
    <p class="adm-rental-choice-source">{{ $sentence }}</p>
@endif

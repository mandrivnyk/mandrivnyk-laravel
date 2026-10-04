{{--
    P-111: models of one tab, dragged into place. No comments inside HTML attributes, and no Tailwind
    utilities: the panel loads only `occ-` rules from resources/css/filament/rental/occupancy-board.css.
--}}
<x-filament-panels::page>
    <div class="occ-order-tabs" data-occ="order-tabs">
        @foreach ($this->tabOptions() as $key => $name)
            <button type="button" class="occ-tab @if ((string) $key === $this->openTab()) occ-tab-on @endif" data-tab="{{ $key }}" wire:click="$set('tab', '{{ $key }}')">{{ $name }}</button>
        @endforeach
    </div>

    {{ $this->table }}
</x-filament-panels::page>

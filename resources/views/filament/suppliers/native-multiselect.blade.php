{{-- P-520: see NativeMultiSelect. No utility classes (the panel loads only its own CSS, ADR 0019): inline width only. --}}
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <select multiple size="{{ $getRows() }}" style="width:100%" wire:model="{{ $getStatePath() }}" id="{{ $getId() }}">
        @foreach ($getOptions() as $value => $label)
            <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
    </select>
</x-dynamic-component>

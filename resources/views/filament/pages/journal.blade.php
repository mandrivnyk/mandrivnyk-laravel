{{--
    P-280: the journals as one list, read-only. Not one control here changes a journal: the only
    controls are the filters, tabs and pages. Tabs come from the registry (`$this->tabs`), never from a list
    written in this file. Styling: the published fi-clients-* classes and Filament's own components (ADR 0019);
    no inline styles, no utility classes. Time through ShopTime (P-237). Everything is escaped, nothing raw.
--}}
<x-filament-panels::page>
    <x-filament::tabs data-journal-tabs>
        <x-filament::tabs.item :active="$tab === ''" wire:click="$set('tab', '')" data-journal-tab="all" :badge="array_sum($this->counts)">
            {{ __('Усе') }}
        </x-filament::tabs.item>
        @foreach ($this->tabs as $item)
            <x-filament::tabs.item :active="$tab === $item['key']" wire:click="$set('tab', '{{ $item['key'] }}')" wire:key="journal-tab-{{ $item['key'] }}" data-journal-tab="{{ $item['key'] }}" :badge="$item['count']">
                {{ $item['tab'] }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    <x-filament::section :heading="__('Пошук і фільтри')" compact data-journal-filters>
        <div class="adm-filt">
            <x-filament::input.wrapper class="adm-filt-search">
                <x-filament::input type="search" wire:model.live.debounce.400ms="search" placeholder="{{ __('Пошук по тексту запису') }}" data-journal-search />
            </x-filament::input.wrapper>
            <x-filament::input.wrapper class="adm-filt-select">
                <x-filament::input.select wire:model.live="actor" data-journal-actor>
                    <option value="">{{ __('Хто: усі') }}</option>
                    @foreach ($this->actors as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper class="adm-filt-select">
                <x-filament::input.select wire:model.live="kind" data-journal-kind>
                    <option value="">{{ __('Вид події: будь-який') }}</option>
                    @foreach ($this->kinds as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-admin.date-input class="adm-filt-date" wire:model.live="from" aria-label="{{ __('Від дати') }}" data-journal-from />
            <x-admin.date-input class="adm-filt-date" wire:model.live="to" aria-label="{{ __('До дати') }}" data-journal-to />
            <label class="adm-filt-check">
                <x-filament::input.checkbox wire:model.live="withImported" data-journal-legacy />
                {{ __(\App\Filament\Pages\Journal::SHOW_IMPORTED) }}
            </label>
        </div>
    </x-filament::section>

    @if ($this->hiddenImported > 0)
        <p class="fi-clients-muted" data-journal-hidden>{{ __('Приховано :count записів, перенесених із легасі: у них немає автора, бо легасі імен співробітників не зберегло. Щоб побачити їх, увімкніть перемикач.', ['count' => $this->hiddenImported]) }}</p>
    @endif

    @php($entries = $this->entries)
    @if ($entries->isEmpty())
        <p class="fi-clients-muted" data-journal-empty>{{ __('Записів немає: за цими умовами журнал порожній, або в цьому журналі ще нічого не записано.') }}</p>
    @else
        <table class="fi-clients-table adm-rows" data-journal-table>
            <thead>
                <tr>
                    <th>{{ __('Коли') }}</th>
                    <th>{{ __('Хто') }}</th>
                    <th>{{ __('Де') }}</th>
                    <th>{{ __('Що') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    <tr wire:key="journal-row-{{ $this->rowId($entry) }}" data-journal-row="{{ $this->rowId($entry) }}">
                        <td>{{ \App\Modules\Rental\ShopTime::format($entry->when) }}</td>
                        <td>{{ $entry->actorKnown ? $entry->actor : __($entry->actor) }}</td>
                        <td>
                            @if ($entry->url !== null)
                                <a href="{{ $entry->url }}" data-journal-link>{{ $entry->subject }}</a>
                            @else
                                {{ $entry->subject }}
                            @endif
                        </td>
                        <td>{{ $entry->text }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <x-filament::pagination :paginator="$entries" />
    @endif
</x-filament-panels::page>

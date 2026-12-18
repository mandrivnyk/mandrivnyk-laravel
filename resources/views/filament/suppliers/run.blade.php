{{--
    P-534: one run. Every value is a column of the run; the file counts nothing. No utility classes: the panel
    does not load them (ADR 0019).
--}}
@php($run = $this->run())
<x-filament-panels::page>
    <p data-run="head">
        {{ $run->supplier?->name }} · {{ \App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ListStockSyncRuns::modeLabel($run->mode) }}
        · {{ \App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ListStockSyncRuns::statusLabel($run->status) }}
        · {{ \App\Modules\Rental\ShopTime::format($run->started_at, 'd.m.Y H:i:s') }}
        @if ($run->file_name !== null && $run->file_name !== '') · {{ $run->file_name }} @endif
    </p>

    @if ($run->error !== null && $run->error !== '')
        <p data-run="error"><strong>{{ __('Причина:') }}</strong> {{ $run->error }}</p>
    @endif

    {{ $this->table }}
</x-filament-panels::page>

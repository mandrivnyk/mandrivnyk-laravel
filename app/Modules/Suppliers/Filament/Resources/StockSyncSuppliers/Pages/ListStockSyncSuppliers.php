<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use Filament\Resources\Pages\ListRecords;

class ListStockSyncSuppliers extends ListRecords
{
    protected static string $resource = StockSyncSupplierResource::class;
}

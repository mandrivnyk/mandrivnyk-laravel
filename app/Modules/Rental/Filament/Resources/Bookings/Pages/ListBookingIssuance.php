<?php

namespace App\Modules\Rental\Filament\Resources\Bookings\Pages;

use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use Filament\Resources\Pages\ListRecords;

class ListBookingIssuance extends ListRecords
{
    protected static string $resource = BookingIssuanceResource::class;
}

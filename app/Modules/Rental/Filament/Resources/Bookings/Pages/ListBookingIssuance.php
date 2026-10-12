<?php

namespace App\Modules\Rental\Filament\Resources\Bookings\Pages;

use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListBookingIssuance extends ListRecords
{
    protected static string $resource = BookingIssuanceResource::class;

    /** P-232: found by name, mounted from a cell of the table, not shown anywhere on its own. */
    public function cancelIssueAction(): Action
    {
        return BookingIssuanceResource::cancelIssueAction();
    }

    /** P-235: the history of a booking, mounted from the cell with its number. */
    public function historyAction(): Action
    {
        return BookingIssuanceResource::historyAction();
    }
}

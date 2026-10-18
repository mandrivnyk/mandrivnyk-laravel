<?php

namespace App\Modules\Rental\Availability;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalLostDemand;
use Carbon\CarbonInterface;

/**
 * P-194 / ADR 0010 item 5: demand the shop could not cover, written down BY A PERSON. The order
 * form shows a collision and offers a button; one press is one call to {@see record()} and one row.
 * Nothing renders into this class: a page view, a refresh, a recalculation write nothing, because
 * "the demand was lost" is the manager's statement, not the system's (ADR 0010: the manager
 * decides, the system only shows).
 *
 * WHAT THE NUMBERS ARE. `asked`, `taken`, `capacity` and `shortfall` are what the manager SAW on
 * the screen at the moment of the press (a snapshot for context), not what is occupied and not
 * the ground of the row. The ground is the press. `taken` is the busiest day of the bookings the
 * form lists ({@see BookingConflicts::peakTaken()}), counted by the unchanged
 * {@see BookingConflicts::find()}: it counts every live booking whatever its strength, so a
 * request (strength 0, ADR 0010) is in it. That is why it is context and never a purchase order.
 *
 * UNKNOWN CAPACITY. A model without entered capacity ({@see CatalogueProduct::capacity()} is
 * null) is recorded too: the person knows the thing was not there. `capacity` and `shortfall` are
 * then null, "not known", not zero (P-107).
 *
 * P-342: the storefront's request writes a row too, with no person: `$actorId` is NULL and reads "the
 * site" (the visitor is not a user, and no service user stands in for them). That row is the system's
 * statement, not a person's press - the owner asked for it: a collision on a request IS the demand the
 * shop could not cover. Nothing here distinguishes the two but the empty actor.
 *
 * NO FOLDING. Not pressed: no row. Pressed twice on two requests: two rows, even for the same
 * manager, the same model and the same hour. The page that offers the button does not offer it
 * again for a request it has already written down, but that is the screen's memory, not a rule
 * here. The site is no different: two requests for the same model and dates are two rows, and nothing
 * here limits how many a public form may write (named in the P-342 report; no suppression is invented).
 */
final class LostDemand
{
    public function record(?int $actorId, CatalogueProduct $product, CarbonInterface $from, CarbonInterface $to, int $asked, ?int $exceptOrderId = null): RentalLostDemand
    {
        $capacity = $product->capacity();
        $taken = BookingConflicts::peakTaken(
            (new BookingConflicts)->find($product->id, $from, $to, $exceptOrderId),
            $from,
            $to,
        );

        return RentalLostDemand::create([
            'catalogue_product_id' => $product->id,
            'date_from' => $from->toDateString(),
            'date_to' => $to->toDateString(),
            'asked' => $asked,
            'taken' => $taken,
            'capacity' => $capacity,
            'shortfall' => $capacity === null ? null : max(0, $asked + $taken - $capacity),
            'actor_id' => $actorId,
        ]);
    }
}

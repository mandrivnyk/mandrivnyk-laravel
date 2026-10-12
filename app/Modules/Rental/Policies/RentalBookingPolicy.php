<?php

namespace App\Modules\Rental\Policies;

use App\Access\PowerLayout;
use App\Models\User;
use App\Modules\Rental\Models\RentalBooking;

/**
 * P-103 / ADR 0028: issue and return are for the full-access role. A booking is
 * not created, edited or deleted from this screen.
 */
class RentalBookingPolicy
{
    public function viewAny(User $user): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function view(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, RentalBooking $booking): bool
    {
        return false;
    }

    public function delete(User $user, RentalBooking $booking): bool
    {
        return false;
    }

    public function issue(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function receive(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    /** P-195: the post is handled by the same people as issuing and receiving. */
    public function dispatchUnit(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function sendBack(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function confirmArrival(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    /** P-121: pinning a unit to a booking and taking the pin off are the same people's acts as issuing. */
    public function pin(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function unpin(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    /** P-169: cancelling is the same people's act as issuing and returning. */
    public function cancel(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    /** P-176: prolonging a rental is the same people's act as issuing and returning. */
    public function extend(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    /** P-183: offering other gear and recording the answer are the same people's act as cancelling. */
    public function offer(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    /** P-183: recording that money was given back. */
    public function refund(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    /** P-232: undoing a mistaken issue corrects history, so it is for full access only (as P-190). */
    public function cancelIssue(User $user, RentalBooking $booking): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }
}

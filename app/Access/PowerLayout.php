<?php

namespace App\Access;

use App\Filament\Pages\Development;
use App\Filament\Pages\HowItIsBuilt;
use App\Filament\Pages\Journal;
use App\Filament\Pages\NewProjectInstruction;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Modules\Content\Filament\Resources\BlogPosts\BlogPostResource;
use App\Modules\Content\Filament\Resources\StaticPages\StaticPageResource;
use App\Modules\Customers\Policies\ClientPolicy;
use App\Modules\Delivery\Filament\Pages\NovaPoshtaDirectoryScreen;
use App\Modules\Orders\Policies\OrderPolicy;
use App\Modules\Orders\Policies\OrderStatusLabelPolicy;
use App\Modules\Rental\Filament\Pages\FleetModelMapScreen;
use App\Modules\Rental\Filament\Pages\LostDemandScreen;
use App\Modules\Rental\Filament\Pages\ModelCapacityScreen;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use App\Modules\Rental\Filament\Resources\BoardMarks\BoardMarkResource;
use App\Modules\Rental\Policies\DepositPolicy;
use App\Modules\Rental\Policies\FleetUnitPolicy;
use App\Modules\Rental\Policies\RentalBookingPolicy;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;

/**
 * P-248 / ADR 0031: where every ability and every screen lives. Each item is under exactly one
 * power, and PowerLayoutTest stops the build when one is under none, under two, or names something
 * that does not exist. There is no default: asking for an item without a home throws
 * ({@see UnhomedAbility}), it is not answered yes and not answered no.
 *
 * Items are written as `PolicyClass::method` for an ability and `ScreenClass` for a screen that
 * has its own `canAccess`. A policy method asks {@see grants()}, a screen asks {@see opens()};
 * neither names a power itself, so what a power means is written here once and cannot drift from
 * what the policy checks.
 *
 * A method that is `return false` for everyone (create/delete of a booking, a status caption, a
 * fleet unit) is homed all the same: it is still an ability, and it must not be possible to add
 * one and forget it. Its answer stays "no" whatever the role holds; the home only says which area
 * it belongs to, should the rule ever change.
 *
 * Judgement calls the ADR did not name (for the owner to confirm):
 * - `RentalBookingPolicy::refund` (P-183, money given back after a cancellation or replacement)
 *   is under Rental, with cancel and offer, not under Deposits (which is the deposit's own take,
 *   return and withhold).
 * - `LostDemandScreen` is under Setup, as its own docblock says it is "like the capacity screen".
 * - `OccupancyBoard` is under Rental: it is the board of bookings.
 * Catalogue holds nothing yet: the catalogue screens have no check of their own today (every staff
 * user opens them), so there is no ability or screen to home there.
 */
final class PowerLayout
{
    /**
     * @return array<string, list<string>> power value => items
     */
    public static function homes(): array
    {
        return [
            Power::Clients->value => [
                ...self::policy(ClientPolicy::class, 'viewAny', 'view', 'revokeClaim'),
            ],
            Power::Orders->value => [
                ...self::policy(OrderPolicy::class, 'viewAny', 'view', 'create', 'transition', 'update', 'leaveNote'),
            ],
            Power::Rental->value => [
                ...self::policy(
                    RentalBookingPolicy::class,
                    'viewAny', 'view', 'create', 'update', 'delete',
                    'issue', 'receive', 'dispatchUnit', 'sendBack', 'confirmArrival',
                    'pin', 'unpin', 'cancel', 'extend', 'offer', 'refund', 'cancelIssue',
                ),
                OccupancyBoard::class,
            ],
            Power::Deposits->value => [
                ...self::policy(DepositPolicy::class, 'viewAny', 'view', 'update'),
            ],
            Power::Fleet->value => [
                ...self::policy(FleetUnitPolicy::class, 'viewAny', 'view', 'create', 'update', 'inspect', 'reinstate', 'delete'),
            ],
            Power::Catalogue->value => [],
            Power::Setup->value => [
                ...self::policy(OrderStatusLabelPolicy::class, 'viewAny', 'view', 'update', 'create', 'delete', 'deleteAny'),
                FleetModelMapScreen::class,
                ModelCapacityScreen::class,
                LostDemandScreen::class,
                ShopSettings::class,
                NovaPoshtaDirectoryScreen::class,
                BoardGroupResource::class,
                BoardMarkResource::class,
                // P-516: the credentials of a supplier profile. Setup, not daily work - and not
                // fullAccessOnly, because it does not decide who is let into OUR panel.
                StockSyncSupplierResource::class,
                // P-550: the texts of the site's pages (Rules, FAQ, Delivery). Setup, as the other things that are not daily
                // work and change how the SITE reads; not fullAccessOnly - it does not decide who is let into the panel.
                StaticPageResource::class,
                // P-631: the picture of a post of the blog, and only that. Setup for the same reason the
                // line above gives: not daily work, and it changes how the SITE reads.
                BlogPostResource::class,
            ],
            Power::Development->value => [
                Development::class,
                HowItIsBuilt::class,
                NewProjectInstruction::class,
            ],
        ];
    }

    /**
     * P-258: screens that no POWER opens - only full access does (ADR 0031 item 6). The roles screen
     * and the users screen (P-259) are two, and the journals screen (P-280) the third: they decide who holds which power and who is let in, so a power cannot be what lets you in, and a
     * ninth power would be a lie about who opens it. They live BESIDE {@see homes()}, not in it: the
     * layout keeps its place for each of the eight powers and for no other. The completeness guard
     * still sees them, so a screen of this kind cannot be left without a home either.
     *
     * @return list<string>
     */
    public static function fullAccessOnly(): array
    {
        return [
            RoleResource::class,
            UserResource::class,
            Journal::class,
        ];
    }

    /** The answer of a screen that only full access opens. Asking for one not listed stops, as everywhere. */
    public static function opensForFullAccess(?User $user, string $screen): bool
    {
        if (! in_array($screen, self::fullAccessOnly(), true)) {
            throw UnhomedAbility::for($screen);
        }

        return $user?->hasFullAccess() ?? false;
    }

    /** The power that owns the item, or null when nobody does. */
    public static function homeOf(string $item): ?Power
    {
        foreach (self::homes() as $power => $items) {
            if (in_array($item, $items, true)) {
                return Power::from($power);
            }
        }

        return null;
    }

    /** The answer of a policy method: does the user hold the power the ability lives under. */
    public static function grants(?User $user, string $policy, string $ability): bool
    {
        return self::holds($user, $policy.'::'.$ability);
    }

    /** The answer of a screen's `canAccess`. */
    public static function opens(?User $user, string $screen): bool
    {
        return self::holds($user, $screen);
    }

    private static function holds(?User $user, string $item): bool
    {
        $home = self::homeOf($item) ?? throw UnhomedAbility::for($item);

        return $user?->holdsPower($home) ?? false;
    }

    /** @return list<string> */
    private static function policy(string $class, string ...$abilities): array
    {
        return array_map(fn (string $ability) => $class.'::'.$ability, $abilities);
    }
}

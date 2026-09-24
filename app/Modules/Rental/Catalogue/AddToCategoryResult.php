<?php

namespace App\Modules\Rental\Catalogue;

/**
 * Outcome of `CategoryMembership::add()` (P-09, "Додати в категорію"). Plain
 * data, same spirit as `CategoryNode`: no Filament dependency, so the admin
 * page only turns this into a notification, it does not compute it.
 */
final class AddToCategoryResult
{
    public function __construct(
        public readonly int $added,
        public readonly int $alreadyPresent,
    ) {}
}

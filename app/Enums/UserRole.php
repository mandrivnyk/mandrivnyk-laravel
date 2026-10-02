<?php

namespace App\Enums;

/**
 * P-67 / ADR 0028: what a panel user may see inside the panel. Names describe
 * the boundary (personal data of clients and orders), not a job title.
 * Stored as a plain varchar(16) in `users.role`; no DB enum (CLAUDE.md).
 * A user with no role (null) has no access to personal data either.
 */
enum UserRole: string
{
    /** Everything, including clients and orders (names, phones, addresses). */
    case FullAccess = 'full_access';

    /** Catalogue and the rest of the panel, but no client or order data. */
    case CatalogueOnly = 'catalogue_only';
}

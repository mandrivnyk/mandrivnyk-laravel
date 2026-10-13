<?php

namespace App\Access;

/** P-272: the five things the journal of access records; one per action. Stored as varchar(16), no DB enum. */
enum AccessEventType: string
{
    case RoleCreated = 'role_created';
    case RoleUpdated = 'role_updated';
    case RoleDeleted = 'role_deleted';
    case Granted = 'granted';
    case Revoked = 'revoked';
}

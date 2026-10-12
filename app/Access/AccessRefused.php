<?php

namespace App\Access;

use RuntimeException;

/**
 * P-248 / ADR 0031: a guard of the access itself said no (a built-in role, the last holder of full
 * access, a user who is revoked rather than deleted). Not an authorization failure: the actor may
 * have had the right, and the answer would be the same.
 */
class AccessRefused extends RuntimeException {}

<?php

namespace App\Modules\Suppliers\Enrichment;

use RuntimeException;

/** P-682: the source could not say what this row has. The message is for the operator and carries no url or credential. */
class EnrichmentFailed extends RuntimeException {}

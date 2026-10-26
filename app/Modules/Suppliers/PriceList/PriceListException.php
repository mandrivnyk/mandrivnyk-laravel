<?php

namespace App\Modules\Suppliers\PriceList;

use RuntimeException;

/**
 * P-486: what the legacy plugin threw as `waException` while reading a price list - a file that is not
 * there, not a spreadsheet, or damaged. One exception for the whole folder, because the readers say the
 * same kinds of thing and nothing above them tells those cases apart.
 */
class PriceListException extends RuntimeException {}

<?php

namespace App\Modules\Suppliers\PriceList\Source;

use App\Modules\Suppliers\PriceList\PriceListException;

/**
 * P-487: a price list that did not arrive, WITH its reason. The detail is for a person reading the
 * report - a status code, a folder, a size - and it is built by the thrower, never from a url or a
 * credential: {@see PriceListFetcher::safeUrl()} is what a url has to pass through first.
 */
class FetchFailure extends PriceListException
{
    public function __construct(public readonly FetchReason $reason, public readonly string $detail = '')
    {
        parent::__construct(trim($reason->sentence().' '.$detail));
    }

    /** P-680: what the panel says: the reason in its language, the detail (a path, a status code) as it is. */
    public function translated(): string
    {
        return trim($this->reason->translated().' '.$this->detail);
    }
}

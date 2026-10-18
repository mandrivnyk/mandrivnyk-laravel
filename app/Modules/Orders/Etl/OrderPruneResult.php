<?php

namespace App\Modules\Orders\Etl;

/** P-333: what {@see OrderPruner} found and did. Ids and counts only. */
class OrderPruneResult
{
    /** @var list<int> */
    public array $requested = [];

    /** @var list<int> named, but not an order of ours */
    public array $notOurs = [];

    /** @var list<int> named, but the source still selects it */
    public array $stillInSource = [];

    /** @var list<int> named, but not a prokat order */
    public array $notProkat = [];

    /** @var array<string, int> rows of other tables that hold the named orders */
    public array $held = [];

    /** @var array<string, int> */
    public array $before = [];

    /** @var array<string, int> */
    public array $after = [];

    /** @var array<string, int> */
    public array $removed = [];

    public string $moneyBefore = '0';

    public bool $applied = false;

    public function refused(): bool
    {
        return $this->notOurs !== [] || $this->stillInSource !== [] || $this->notProkat !== [] || $this->held !== [];
    }
}

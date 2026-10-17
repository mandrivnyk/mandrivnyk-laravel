<?php

namespace Tests\Support\Rental;

use App\Modules\Rental\Etl\LegacyCollectionSource;
use Illuminate\Support\Collection;

/** In-memory stand-in for the legacy set and related tables — P-309. */
class FakeLegacyCollectionSource implements LegacyCollectionSource
{
    public array $sets = [];

    public array $setProducts = [];

    public array $related = [];

    public array $products = [];

    public function set(string $id, string $name, int $sort = 0): static
    {
        $this->sets[$id] = (object) ['id' => $id, 'name' => $name, 'type' => 0, 'rule' => null, 'count' => 0, 'sort' => $sort, 'create_datetime' => '2018-10-27 14:57:01', 'edit_datetime' => null];

        return $this;
    }

    public function member(string $setId, int $productId, int $sort = 0): static
    {
        $this->setProducts[] = (object) ['set_id' => $setId, 'product_id' => $productId, 'sort' => $sort];

        return $this;
    }

    public function link(int $from, string $type, int $to): static
    {
        $this->related[] = (object) ['product_id' => $from, 'type' => $type, 'related_product_id' => $to];

        return $this;
    }

    public function product(int $id, int $status = 1): static
    {
        $this->products[$id] = (object) ['id' => $id, 'status' => $status];

        return $this;
    }

    public function sets(): Collection
    {
        return collect(array_values($this->sets));
    }

    public function setProducts(): Collection
    {
        return collect($this->setProducts);
    }

    public function related(): Collection
    {
        return collect($this->related);
    }

    public function products(): Collection
    {
        return collect(array_values($this->products));
    }
}

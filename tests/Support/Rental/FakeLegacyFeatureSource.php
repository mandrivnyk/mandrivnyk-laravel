<?php

namespace Tests\Support\Rental;

use App\Modules\Rental\Etl\LegacyFeatureSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for the real `legacy_prokat` connection, for P-89
 * (docs/tasks/P-89-features-etl.md) — CLAUDE.md: "Тести не ходять у
 * легасі-базу: перетворення перевіряються на фікстурах."
 */
class FakeLegacyFeatureSource implements LegacyFeatureSource
{
    /** @var list<object> */
    private array $products = [];

    /** @var list<object> */
    private array $types = [];

    /** @var list<object> */
    private array $features = [];

    /** @var list<object> */
    private array $typeFeatures = [];

    /** @var list<object> */
    private array $dictionary = [];

    /** @var list<object> */
    private array $links = [];

    /** @var array<int, string> */
    private array $featureUk = [];

    /** @var array{varchar: array<int, string>, color: array<int, string>} */
    private array $valueUk = ['varchar' => [], 'color' => []];

    public function addProduct(int $id, int $typeId): static
    {
        $this->products[] = (object) ['id' => $id, 'type_id' => $typeId];

        return $this;
    }

    public function addType(int $id, ?string $name, int $sort = 0, ?string $icon = null): static
    {
        $this->types[] = (object) ['id' => $id, 'name' => $name, 'icon' => $icon, 'sort' => $sort];

        return $this;
    }

    public function addFeature(int $id, string $code, ?string $name, string $type, bool $selectable = false, bool $multiple = false, ?int $parentId = null, string $status = 'public'): static
    {
        $this->features[] = (object) [
            'id' => $id, 'parent_id' => $parentId, 'code' => $code, 'status' => $status, 'name' => $name,
            'type' => $type, 'selectable' => $selectable ? 1 : 0, 'multiple' => $multiple ? 1 : 0,
        ];

        return $this;
    }

    public function addTypeFeature(int $typeId, int $featureId, int $sort = 0): static
    {
        $this->typeFeatures[] = (object) ['type_id' => $typeId, 'feature_id' => $featureId, 'sort' => $sort];

        return $this;
    }

    public function addText(int $featureId, int $id, string $text, int $sort = 0): static
    {
        $this->dictionary[] = (object) ['feature_id' => $featureId, 'id' => $id, 'sort' => $sort, 'value' => $text, 'unit' => null, 'base' => null, 'code' => null];

        return $this;
    }

    public function addColour(int $featureId, int $id, string $text, ?int $code, int $sort = 0): static
    {
        $this->dictionary[] = (object) ['feature_id' => $featureId, 'id' => $id, 'sort' => $sort, 'value' => $text, 'unit' => null, 'base' => null, 'code' => $code];

        return $this;
    }

    public function addDimension(int $featureId, int $id, float $value, string $unit, float $base, int $sort = 0): static
    {
        $this->dictionary[] = (object) ['feature_id' => $featureId, 'id' => $id, 'sort' => $sort, 'value' => $value, 'unit' => $unit, 'base' => $base, 'code' => null];

        return $this;
    }

    public function addNumber(int $featureId, int $id, float $value, int $sort = 0): static
    {
        $this->dictionary[] = (object) ['feature_id' => $featureId, 'id' => $id, 'sort' => $sort, 'value' => $value, 'unit' => null, 'base' => null, 'code' => null];

        return $this;
    }

    public function addLink(int $productId, int $featureId, int $valueId, ?int $skuId = null): static
    {
        $this->links[] = (object) ['product_id' => $productId, 'sku_id' => $skuId, 'feature_id' => $featureId, 'feature_value_id' => $valueId];

        return $this;
    }

    public function addFeatureUkName(int $featureId, string $name): static
    {
        $this->featureUk[$featureId] = $name;

        return $this;
    }

    public function addValueUk(string $family, int $valueId, string $text): static
    {
        $this->valueUk[$family][$valueId] = $text;

        return $this;
    }

    public function products(): Collection
    {
        return collect($this->products);
    }

    public function types(): Collection
    {
        return collect($this->types);
    }

    public function features(): Collection
    {
        return collect($this->features);
    }

    public function typeFeatures(): Collection
    {
        return collect($this->typeFeatures);
    }

    public function dictionary(): Collection
    {
        return collect($this->dictionary);
    }

    public function links(): Collection
    {
        return collect($this->links);
    }

    public function featureUkNames(): array
    {
        return $this->featureUk;
    }

    public function valueUkNames(): array
    {
        return $this->valueUk;
    }
}

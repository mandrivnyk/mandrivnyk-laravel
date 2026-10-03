<?php

namespace Tests\Support\Rental;

use App\Modules\Rental\Etl\LegacyTagSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for the real `legacy_prokat` connection, for P-92
 * (docs/tasks/P-92-product-tags-keywords.md). The fixture is the legacy data
 * as it would be *after* the scope was applied, except `totals()`, which the
 * test sets by hand when it wants the out-of-scope numbers to differ.
 */
class FakeLegacyTagSource implements LegacyTagSource
{
    /** @var list<object> */
    private array $tags = [];

    /** @var list<object> */
    private array $links = [];

    /** @var array<int, string> */
    private array $uk = [];

    /** @var list<object> */
    private array $keywords = [];

    public function addTag(int $id, string $name): static
    {
        $this->tags[] = (object) ['id' => $id, 'name' => $name];

        return $this;
    }

    public function addLink(int $productId, int $tagId): static
    {
        $this->links[] = (object) ['product_id' => $productId, 'tag_id' => $tagId];

        return $this;
    }

    public function addUk(int $tagId, string $name): static
    {
        $this->uk[$tagId] = $name;

        return $this;
    }

    public function addKeywords(int $productId, string $keywords): static
    {
        $this->keywords[] = (object) ['product_id' => $productId, 'keywords' => $keywords];

        return $this;
    }

    public function removeLink(int $productId, int $tagId): static
    {
        $this->links = array_values(array_filter(
            $this->links,
            fn ($l) => ! ($l->product_id === $productId && $l->tag_id === $tagId),
        ));

        return $this;
    }

    public function tags(): Collection
    {
        return collect($this->tags);
    }

    public function productTags(): Collection
    {
        return collect($this->links);
    }

    public function totals(): array
    {
        return ['tags' => count($this->tags), 'links' => count($this->links)];
    }

    public function tagUkNames(): array
    {
        return $this->uk;
    }

    public function productKeywords(): Collection
    {
        return collect($this->keywords);
    }
}

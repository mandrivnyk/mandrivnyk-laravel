<?php

namespace Tests\Support\Content;

use App\Modules\Content\Etl\LegacyPageSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for `legacy_prokat.shop_page` — P-308.
 */
class FakeLegacyPageSource implements LegacyPageSource
{
    /** @var array<int, object> */
    private array $rows = [];

    public function add(int $id, string $route, string $url, string $name, string $content, int $status = 1, int $sort = 1, string $title = '', string $created = '2020-01-01 10:00:00', string $updated = '2021-02-02 11:00:00', ?string $description = null): static
    {
        $this->rows[$id] = (object) [
            'id' => $id, 'parent_id' => null, 'domain' => 'prokat.example', 'route' => $route, 'name' => $name,
            'title' => $title, 'url' => $url, 'full_url' => $url, 'content' => $content, 'create_datetime' => $created,
            'update_datetime' => $updated, 'sort' => $sort, 'status' => $status, 'content_md5' => md5($content), 'description' => $description,
        ];

        return $this;
    }

    public function remove(int $id): static
    {
        unset($this->rows[$id]);

        return $this;
    }

    public function pages(): Collection
    {
        return collect(array_values($this->rows));
    }
}

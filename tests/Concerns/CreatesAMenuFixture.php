<?php

namespace Tests\Concerns;

use App\Modules\Content\Models\Blog;
use App\Modules\Rental\Models\CatalogueCategory;

/**
 * P-451: a small catalogue tree (three levels, one inactive branch, the repair root) and a blog with four posts,
 * for the feature test and the browser scenario of the storefront's menu.
 */
trait CreatesAMenuFixture
{
    use CreatesStorefrontRecords;

    /** @return list<string> slugs that must be reachable from every page */
    protected function menuFixture(): array
    {
        $tents = $this->category('mn-tents', uk: 'Намети');
        $tent2 = $this->category('mn-tent-2', uk: 'Двомісні намети');
        $tent2->update(['parent_id' => $tents->id]);
        $deep = $this->category('mn-tent-2-light', uk: 'Легкі двомісні');
        $deep->update(['parent_id' => $tent2->id]);
        $hidden = $this->category('mn-hidden', false, uk: 'Прихована');
        $hidden->update(['parent_id' => $tents->id]);
        $underHidden = $this->category('mn-under-hidden', uk: 'Під прихованою');
        $underHidden->update(['parent_id' => $hidden->id]);
        foreach (['mn-bags', 'mn-skis', 'mn-furniture', 'mn-extra'] as $i => $slug) {
            $this->category($slug, uk: 'Розділ '.($i + 1));
        }
        $this->category('remont-turisticheskogo-snaryazheniya', uk: 'Ремонт спорядження');

        $blog = Blog::create(['locale' => 'uk', 'slug' => 'turistichniy-prokat-mandrivnyk', 'name' => 'Блог', 'status' => 'public', 'sort' => 0]);
        foreach ([['oldest', '2024-01-10'], ['second', '2024-02-19'], ['third', '2024-03-05'], ['newest', '2024-04-21']] as [$slug, $date]) {
            $blog->posts()->create(['slug' => $slug, 'title' => 'Стаття '.$slug, 'status' => 'published', 'published_at' => $date.' 10:00:00', 'body' => '<p>b</p>']);
        }
        $blog->posts()->create(['slug' => 'draft', 'title' => 'Стаття draft', 'status' => 'draft', 'published_at' => '2024-05-01 10:00:00', 'body' => '<p>b</p>']);

        return ['mn-tents', 'mn-tent-2', 'mn-tent-2-light', 'mn-bags', 'mn-skis', 'mn-furniture', 'mn-extra', 'remont-turisticheskogo-snaryazheniya'];
    }
}

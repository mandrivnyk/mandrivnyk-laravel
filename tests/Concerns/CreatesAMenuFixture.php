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

    /**
     * P-451 (returned 24.10): the catalogue as the shop really has it, for the tests that MEASURE a page - five roots with the real
     * long names, and the sub-sections they hang (read from the dev data 2026-10-24: 4 + the repair root; 19, 4, 2, 12 and 0 children).
     * The first menu fixture had one short name, so the bar was one line in the test and four on the live page, and a test that
     * measures the first screen was green over a page nobody sees. The repair root is the fifth: behind the dots, as on the shop.
     *
     * @return array<string, list<string>> root slug => its children's slugs
     */
    protected function realCatalogue(): array
    {
        $shape = [
            'prokat-turisticheskogo-snaryazheniya-Kiev' => ['Прокат туристичного спорядження', ['Прокат наметів', 'Прокат рюкзаків', 'Прокат спальників', 'Прокат килимків', 'Прокат тентів та шатрів', 'Прокат термохолодильника, термосумок']],
            'prokat-alpinistskogo-snaryazheniya-Kiev' => ['Прокат альпіністського спорядження', ['Прокат кішок', 'Прокат снігоступів', 'Прокат касок для альпінізму']],
            'prokat-mebeli-dlya-otdykha' => ['Прокат меблів для відпочинку', ['Прокат столів для кемпінгу', 'Прокат стільців для кемпінгу']],
            'prokat-gornolyzhnogo-snaryazheniya-Kiev' => ['Прокат гірськолижного спорядження', ['Прокат бігових лиж', 'Прокат гірських лиж', 'Прокат шолома для сноуборду та лиж']],
            'remont-turisticheskogo-snaryazheniya' => ['Ремонт спорядження', []],
        ];

        $made = [];
        foreach ($shape as $slug => [$name, $children]) {
            $root = $this->category($slug, uk: $name);
            $made[$slug] = [];
            foreach ($children as $i => $child) {
                $slugChild = $slug.'-'.($i + 1);
                $this->category($slugChild, uk: $child)->update(['parent_id' => $root->id]);
                $made[$slug][] = $slugChild;
            }
        }

        return $made;
    }
}

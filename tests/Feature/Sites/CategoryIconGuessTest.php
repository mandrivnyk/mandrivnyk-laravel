<?php

namespace Tests\Feature\Sites;

use App\Modules\Sites\Support\CategoryIconGuess;
use App\Modules\Sites\Support\CategoryIcons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-642 (the owner, 08.11): every section gets a sign without him choosing one.
 *
 * The guess is words in ORDER, and the order is the whole design - the phrases of this shop overlap, so
 * «лижні черевики» has to be tried before «лижі» and «намет» before «тент». What is held here is that
 * order, the inheritance from a parent, the silence when the words say nothing, and the one thing that
 * would be invisible if it broke: a word pointing at a glyph the sprite does not carry.
 */
class CategoryIconGuessTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    public function test_every_word_in_the_map_points_at_a_glyph_the_set_really_has(): void
    {
        // `<use>` on a symbol that is not there draws NOTHING - no error, no empty box, no test anywhere
        // else would notice. So the map is checked against the set itself.
        foreach (CategoryIconGuess::WORDS as $word => $icon) {
            $this->assertTrue(CategoryIcons::has($icon), "«{$word}» names {$icon}, which the set does not have");
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function phrases(): array
    {
        return [
            // The pairs that overlap, which is what the order of the map is for.
            'ski boots before skis' => ['Прокат лижних черевиків', 'cat-ski-boots'],
            'a mask before skis' => ['Прокат гірськолижної маски', 'cat-goggles'],
            'poles before skis' => ['Прокат лижних палиць', 'cat-poles'],
            'a case before skis' => ['Прокат чохла для сноуборду та лиж', 'cat-case'],
            'protection before snowboards' => ['Прокат захисту для сноуборду', 'cat-protection'],
            'a helmet before snowboards' => ['Прокат шолома для сноуборду та лиж', 'cat-helmet'],
            'clothing before skis' => ['Оренда одягу для лиж та сноуборду', 'cat-clothing'],
            'a tent before an awning' => ['Прокат зимових наметів', 'cat-tent'],
            'an awning when it IS one' => ['Прокат тентів та шатрів', 'cat-awning'],
            // And the plain ones.
            'skis' => ['Прокат гірських лиж', 'cat-ski'],
            'a backpack' => ['Рюкзаки 60л', 'cat-backpack'],
            'crampons' => ['Прокат кішок', 'cat-crampons'],
            'snowshoes' => ['Прокат снігоступів', 'cat-snowshoes'],
            'an ice axe' => ['Прокат льодорубів', 'cat-ice-axe'],
            'a grill' => ['Прокат мангалу з шампурами', 'cat-grill'],
            'a table' => ['Прокат столів для кемпінгу', 'cat-table'],
            'a chair' => ['Прокат стільців для кемпінгу', 'cat-chair'],
            'repair' => ['Ремонт спорядження', 'cat-repair'],
        ];
    }

    #[DataProvider('phrases')]
    public function test_the_words_pick_the_sign_the_phrase_is_about(string $name, string $icon): void
    {
        $this->assertSame($icon, CategoryIconGuess::forWords($name));
    }

    public function test_the_words_say_nothing_about_a_subject_they_do_not_name(): void
    {
        $this->assertNull(CategoryIconGuess::forWords('Прокат байдарок'));
        $this->assertNull(CategoryIconGuess::forWords(null));
        $this->assertNull(CategoryIconGuess::forWords(''));
    }

    public function test_a_section_the_words_miss_inherits_the_sign_of_its_parent(): void
    {
        $tree = [
            ['id' => 1, 'parent_id' => null, 'name' => 'Прокат наметів', 'slug' => 'tents'],
            ['id' => 2, 'parent_id' => 1, 'name' => 'Щось без слова', 'slug' => 'x'],
            ['id' => 3, 'parent_id' => 2, 'name' => 'І це теж', 'slug' => 'y'],
            ['id' => 4, 'parent_id' => null, 'name' => 'Прокат байдарок', 'slug' => 'kayaks'],
            ['id' => 5, 'parent_id' => 4, 'name' => 'Теж нічого', 'slug' => 'z'],
        ];

        $guessed = CategoryIconGuess::forTree($tree);

        $this->assertSame('cat-tent', $guessed[1]);
        $this->assertSame('cat-tent', $guessed[2], 'a child takes its parent\'s sign');
        $this->assertSame('cat-tent', $guessed[3], 'and a grandchild walks up until the words said something');
        $this->assertNull($guessed[4]);
        $this->assertNull($guessed[5], 'a parent that is silent passes nothing down');
    }

    public function test_a_loop_in_the_tree_does_not_hang_the_walk(): void
    {
        // Not a shape the data should ever have, and exactly why the walk carries a guard: without it this
        // call never returns, and a command that never returns is worse than one that is wrong.
        $guessed = CategoryIconGuess::forTree([
            ['id' => 1, 'parent_id' => 2, 'name' => 'Без слова', 'slug' => 'a'],
            ['id' => 2, 'parent_id' => 1, 'name' => 'Теж без', 'slug' => 'b'],
        ]);

        $this->assertNull($guessed[1]);
        $this->assertNull($guessed[2]);
    }

    public function test_a_transliterated_slug_says_nothing_which_is_why_the_unnamed_rows_stay_plain(): void
    {
        // Measured on dev, 08.11: 13 sections get no sign, and every one of them is a legacy row with no
        // Ukrainian name - `prokat-baydarok-Kiev` and the like. The slug is read, but a Ukrainian word is
        // not in a transliterated one, so it cannot speak. All 13 are inactive: none is on the storefront.
        $this->assertNull(CategoryIconGuess::forWords('', 'prokat-nametiv'));
        $this->assertSame('cat-tent', CategoryIconGuess::forWords('', 'прокат-наметів'), 'a slug that DOES carry the word speaks');
    }
}

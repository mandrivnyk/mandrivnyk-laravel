<?php

namespace App\Modules\Sites\Support;

/**
 * P-632 (the owner, 07.11): the set of signs a section of the catalogue may wear beside its name.
 *
 * The signs live in ONE sprite drawn in the line of this theme - 24x24, no fill, the stroke from the
 * stylesheet - and this class is the only list of them. The admin offers exactly this list, the side
 * catalogue prints exactly what is chosen from it, and `CategoryIconsTest` holds the two ends together:
 * every id named here is a `<symbol>` in the file, and every symbol in the file is named here. A sign
 * added to the file and not to this list would be invisible to the editor; one named here and not drawn
 * would be an empty square on the page.
 *
 * The sign belongs to the CATEGORY and not to its translation: a tent is a tent in both languages. The
 * name carries the meaning and the sign is decoration, so it is printed `aria-hidden`.
 */
final class CategoryIcons
{
    public const SPRITE = '/images/solar/v3/category-icons.svg';

    /**
     * id => the word the admin shows. The words are the shop's, not the file's: an editor picks «Намет»,
     * not `cat-tent`.
     *
     * @var array<string, string>
     */
    public const ICONS = [
        'cat-tent' => 'Намет',
        'cat-backpack' => 'Рюкзак',
        'cat-sleeping-bag' => 'Спальник',
        'cat-mat' => 'Килимок',
        'cat-furniture' => 'Меблі для відпочинку',
        'cat-climbing' => 'Альпіністське спорядження',
        'cat-ski' => 'Гірськолижне спорядження',
        'cat-repair' => 'Ремонт спорядження',
        'cat-rain' => 'Дощовик, пончо',
        'cat-awning' => 'Тент, шатро',
        'cat-lantern' => 'Ліхтарик',
        'cat-burner' => 'Пальник',
        'cat-cookware' => 'Котелки, посуд',
        'cat-cooler' => 'Термосумка',
    ];

    public static function has(?string $id): bool
    {
        return $id !== null && array_key_exists($id, self::ICONS);
    }

    /** The address a `<use>` points at. Null for anything this list does not know, so a stale value prints nothing. */
    public static function href(?string $id): ?string
    {
        return self::has($id) ? self::SPRITE.'#'.$id : null;
    }

    /** @return array<string, string> the list the admin's select is built from */
    public static function options(): array
    {
        return self::ICONS;
    }
}

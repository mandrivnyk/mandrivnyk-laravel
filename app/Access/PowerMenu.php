<?php

namespace App\Access;

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;

/**
 * P-276: what a tick on the role form opens, in the words of the menu. Nothing here is a list kept
 * by hand: it is read from {@see PowerLayout::homes()} and from the panel's own screens, so an item
 * added to the layout shows up on the form with no change to the form.
 *
 * {@see PowerLayout::homes()} holds two kinds of item. A screen class is asked for its own menu
 * label. A `Policy::ability` has no label of its own: the words live in the resource that uses that
 * policy, found by asking which model the resource shows and which policy the gate gives that model.
 * A policy no resource uses adds nothing (its abilities gate actions, not menu entries).
 *
 * This class only describes. It decides nothing about who may open what.
 */
final class PowerMenu
{
    /**
     * @param  array<string, list<string>>|null  $homes  the layout to read; the real one when null (a test passes its own)
     * @return list<string> menu words of the screens the power opens, in the menu's own order; empty when it opens none
     */
    public static function screensOf(Power $power, ?array $homes = null): array
    {
        $found = [];
        foreach (($homes ?? PowerLayout::homes())[$power->value] ?? [] as $item) {
            foreach (str_contains($item, '::') ? self::screensOfPolicy(explode('::', $item)[0]) : [$item] as $screen) {
                $found[$screen] = $screen;
            }
        }

        return self::inMenuOrder(array_values($found));
    }

    /** @return list<string> menu words of the screens no power opens, only full access */
    public static function fullAccessOnlyScreens(): array
    {
        return self::inMenuOrder(PowerLayout::fullAccessOnly());
    }

    /** @return list<string> screen classes whose gate policy is $policy */
    private static function screensOfPolicy(string $policy): array
    {
        $screens = [];
        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $model = $resource::getModel();
            $theirs = $model ? Gate::getPolicyFor($model) : null;
            if ($theirs !== null && $theirs::class === $policy) {
                $screens[] = $resource;
            }
        }

        return $screens;
    }

    /**
     * @param  list<string>  $screens  screen classes
     * @return list<string> labels, ordered by the menu sort and then by name, each once
     */
    private static function inMenuOrder(array $screens): array
    {
        usort($screens, fn (string $a, string $b) => [$a::getNavigationSort() ?? PHP_INT_MAX, $a::getNavigationLabel()]
            <=> [$b::getNavigationSort() ?? PHP_INT_MAX, $b::getNavigationLabel()]);

        return array_values(array_unique(array_map(fn (string $s) => $s::getNavigationLabel(), $screens)));
    }
}

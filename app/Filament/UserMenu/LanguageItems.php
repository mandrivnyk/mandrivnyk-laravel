<?php

namespace App\Filament\UserMenu;

use App\Models\User;
use App\Support\LanguageNames;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;

/**
 * P-672 (ADR 0041): the panel's language, chosen in the user menu.
 *
 * P-97 pinned the admin to Ukrainian with no switch - deliberately, because the storefront was
 * going bilingual and the panel had to stay out of it. ADR 0041 keeps the second half of that
 * (the panel still ignores the storefront's language) and drops the first: the staff pick one of
 * three, uk, en or de. Russian is NOT among them, on purpose: it is a language of the CONTENT,
 * for the customers, not of the people working here.
 *
 * The labels are endonyms - «Українська», «English», «Deutsch» - so they read the same whichever
 * language the panel is currently in, and the switch needs no translation of its own. The language
 * one is already in is marked and does nothing when clicked.
 *
 * An Action rather than a link: the choice is a WRITE, and Livewire carries it with the session's
 * token. A `MenuItem` would be a GET address that changes a row, which another site could make the
 * browser fetch.
 */
final class LanguageItems
{
    /**
     * The endonym of each language the panel offers, keyed by `config('locales.admin')` and in its order.
     *
     * P-674 moved the words themselves to {@see LanguageNames}, where the content forms read them too:
     * Russian was spelled «Русский» on one screen and «Російська» on another, and two files is how that
     * happens. This stays a constant because `AdminLanguageSwitchTest` holds its keys to the config.
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        return LanguageNames::admin();
    }

    /** @return array<string, Action> */
    public static function all(): array
    {
        $items = [];

        foreach ((array) config('locales.admin') as $locale) {
            $items['language_'.$locale] = self::item((string) $locale);
        }

        return $items;
    }

    private static function item(string $locale): Action
    {
        return Action::make('language_'.$locale)
            ->label(self::names()[$locale] ?? $locale)
            ->icon(fn (): Heroicon => self::current() === $locale ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedLanguage)
            ->color(fn (): string => self::current() === $locale ? 'primary' : 'gray')
            // The browser test clicks this, not the label: Filament draws a grouped action as a
            // <button>, so `clickLink` finds nothing, and matching on the endonym would tie the
            // test to the word rather than to the item.
            ->extraAttributes(['data-language' => $locale])
            ->action(function () use ($locale) {
                $user = Filament::auth()->user();

                if ($user instanceof User && $user->locale !== $locale) {
                    $user->forceFill(['locale' => $locale])->save();
                }

                // The page is re-rendered by the server so that every string on it - Filament's chrome
                // and ours alike - comes back in the new language; a Livewire update would only redraw
                // the component the menu hangs on.
                return redirect(request()->headers->get('referer') ?: Filament::getUrl());
            });
    }

    private static function current(): string
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user->adminLocale() : (string) config('locales.default');
    }
}

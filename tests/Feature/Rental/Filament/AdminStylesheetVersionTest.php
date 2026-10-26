<?php

namespace Tests\Feature\Rental\Filament;

use Composer\InstalledVersions;
use Filament\Support\Facades\FilamentAsset;
use Tests\TestCase;

/**
 * ADR 0019, "Пастка: адреса файлу не змінюється, коли змінюється файл"
 * (found on P-20, docs/tasks/P-20-variants-block-layout.md): our own admin
 * stylesheets used to be served as `…css?v=5.8.4.0`, Filament's own version,
 * which does not move when our file does. `filament:assets` rewrote the
 * published copy, the URL stayed the same, and browsers that had already
 * opened the admin kept the old CSS — PHP changes applied, style changes did
 * not, and nothing anywhere reported an error.
 *
 * This is the guard: the `?v=` must be ours, derived from the files'
 * contents (`AppServiceProvider::adminStylesheetsVersion()`), never
 * Filament's.
 */
class AdminStylesheetVersionTest extends TestCase
{
    public function test_our_stylesheets_are_versioned_by_their_own_contents_not_by_filaments_version(): void
    {
        $appVersion = FilamentAsset::getAppVersion();

        $this->assertNotNull($appVersion, 'AppServiceProvider must register an app asset version');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $appVersion, 'the version must be a content digest');
        $this->assertNotSame(
            InstalledVersions::getVersion('filament/support'),
            $appVersion,
            "our stylesheets must not be versioned by Filament's own version"
        );
    }

    public function test_every_registered_stylesheet_url_carries_that_version(): void
    {
        $version = FilamentAsset::getAppVersion();
        $ours = collect(FilamentAsset::getStyles());

        // Every stylesheet AppServiceProvider::ADMIN_STYLESHEETS names —
        // P-21 added the panel-wide `admin-base.css` to that list, P-28 added
        // the gallery-editing controls' own file, P-60 the order card's, and a
        // file outside this list would carry a version that never moves.
        // P-354 added delivery-directory: the state of the Nova Poshta directory.
        // P-380 added how-it-is-built: the page that explains how the project is built.
        // P-383 added new-project: the page with the instruction for the next project.
        // P-502 added toc: the contents of a long page of the group «Проєкт». Its own file because
        // admin-base.css holds the list grid's rules, which a nav with a card background breaks.
        $this->assertSame(
            ['admin-base', 'admin-filters', 'customers-client-card', 'delivery-directory', 'development', 'how-it-is-built', 'how-rental-works', 'new-project', 'orders-order-card', 'orders-order-form', 'rental-board-groups', 'rental-catalogue-attributes', 'rental-catalogue-gallery-editing', 'rental-catalogue-tree', 'rental-catalogue-variants', 'rental-issuance-row', 'rental-model-capacity', 'rental-occupancy-board', 'rental-shop-settings', 'toc'],
            $ours->map(fn ($style) => $style->getId())->sort()->values()->all(),
        );

        foreach ($ours as $style) {
            $this->assertStringContainsString(
                '?v='.$version,
                $style->getHref(),
                "stylesheet {$style->getId()} must carry the content-derived version"
            );
        }
    }

    /**
     * P-39: a stylesheet in AppServiceProvider::ADMIN_STYLESHEETS that was
     * never published renders the admin without styles — silently, no error.
     * `public/css/app/` is gitignored, so on P-28 a new file was registered,
     * all 459 tests stayed green, and only a human eye saw it missing.
     *
     * Where a file should be is asked of the asset itself
     * (`Css::getPublicPath()`, the very method `filament:assets` copies to),
     * not hard-coded: the test stays honest if we ever register a stylesheet
     * with another `relativePublicPath`. "Ours" are the assets of package
     * `app`; Filament's own styles live in `public/css/filament/<package>/`
     * and are not this test's business. Checked by name, one by one.
     */
    /**
     * M-19: the published copy is there, and it is not the file we wrote. Three times in
     * one day — P-134, P-140, P-148 — `filament:assets` had been run, but before the last
     * edit to the CSS, so the browser kept serving the previous version while the report
     * said the step was done. On P-148 the source was d5fdc93b… and the published copy
     * ba68c202…. The defect is silent: no error, nothing red, and the assertion above
     * stays green because the file *is* on disk — it never asked whether it is the same
     * file. Every time it was caught by comparing contents at review, and every time by
     * luck.
     *
     * Both paths are asked of the asset itself — `getPath()` is what `Css::make()` was
     * given, `getPublicPath()` is where `filament:assets` copies it — so nothing here is
     * hard-coded and no stylesheet can be exempt.
     */
    public function test_every_published_stylesheet_of_ours_matches_its_source(): void
    {
        $ours = collect(FilamentAsset::getStyles())
            ->filter(fn ($style) => $style->getPackage() === 'app');

        $this->assertCount(20, $ours, 'expected our twenty registered admin stylesheets');

        $stale = $ours
            ->map(function ($style) {
                $source = (string) $style->getPath();
                $published = $style->getPublicPath();
                if (! is_file($source)) {
                    return "{$style->getId()}: the source is missing ({$source})";
                }
                if (! is_file($published)) {
                    return null; // the assertion above says this, and says it better
                }

                return md5_file($source) === md5_file($published)
                    ? null
                    : "{$style->getId()}: published copy differs from its source ({$published} != {$source})";
            })
            ->filter()
            ->values()
            ->all();

        $this->assertSame(
            [],
            $stale,
            'A published stylesheet is not the file we wrote, so the browser serves the previous version '
            ."while everything else looks done. Run: php artisan filament:assets (public/css/app/ is gitignored). Stale:\n"
            .implode("\n", $stale)
        );
    }

    public function test_every_registered_stylesheet_of_ours_is_published_on_disk(): void
    {
        $ours = collect(FilamentAsset::getStyles())
            ->filter(fn ($style) => $style->getPackage() === 'app');

        $this->assertCount(20, $ours, 'expected our twenty registered admin stylesheets');

        $missing = $ours
            ->reject(fn ($style) => is_file($style->getPublicPath()))
            ->map(fn ($style) => "{$style->getId()} => {$style->getPublicPath()}")
            ->values()
            ->all();

        $this->assertSame(
            [],
            $missing,
            'Registered admin stylesheets are not published, so the admin would render without them. '
            ."Run: php artisan filament:assets (public/css/app/ is gitignored and generated). Missing:\n"
            .implode("\n", $missing)
        );
    }
}

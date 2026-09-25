<?php

namespace App\Modules\Rental\Etl;

/**
 * `rental:catalogue:images:import` — docs/tasks/E-08-images-from-derivatives.md,
 * extended by docs/tasks/E-09-images-small-and-gif.md.
 *
 * E-08 restricted this to `jpg`/`jpeg` and `webp` — the card's own wording
 * at the time. Measured against the real mirror 2026-09-25: that silently
 * dropped 9 rows whose only surviving copies were GIF (the vanished
 * original was itself a GIF, mostly `*-schema.gif` sizing diagrams), and it
 * would have dropped 55 `jpeg`-only and 8 `png`-only candidates too, had any
 * existed among the widest copy for a row — they didn't, but nothing in the
 * rule said they couldn't. E-09's answer: the accepted-extension list is
 * `jpg`, `jpeg`, `webp`, `png`, `gif` — format read, not perceived
 * "quality" — because what we *read* a source in and what we *encode*
 * derivatives as (`ImageDerivativeService::FORMATS`, always AVIF/WebP/JPEG)
 * are unrelated questions. GD decodes all five; refusing to read a `png` or
 * `gif` source bought nothing.
 *
 * Order of `$acceptedExtensions` is also the tie-break order at equal
 * width: `jpg`/`jpeg` first (E-08's original rule, preserved — `jpg` is the
 * legacy row's own `ext` for the majority of rows), then `webp`, then
 * `png`, then `gif`. Constructor-injectable, default
 * `DEFAULT_ACCEPTED_EXTENSIONS` below, so a test can narrow the list without
 * touching production behaviour — see `ImageReconcilerTest`'s "звузь список
 * розширень" case (E-09, "Готово, коли").
 *
 * Width is read from the file itself via `getimagesize()`, never trusted
 * from a filename: the card's own example (`prokat-palatka-alfa2`, product
 * 356) has six differently-named copies — `.970.jpg`, `.750x0.jpg`,
 * `.0x320.jpg`, `.400@2x.jpg`, `.500@2x.jpg`, `.430@2x.jpg` — that all
 * decode to the exact same 532×313 pixels, because the true original was
 * already narrower than every one of those resize targets, so legacy never
 * upscaled it. A filename-based guess would have picked whichever name
 * sorts as "biggest" and been wrong about the true pixel width.
 */
class LegacyDerivativeSelector
{
    /**
     * @var list<string>
     */
    public const DEFAULT_ACCEPTED_EXTENSIONS = ['jpg', 'jpeg', 'webp', 'png', 'gif'];

    /** @var list<string> */
    private readonly array $acceptedExtensions;

    /** @var list<string> normalised (jpeg -> jpg), de-duplicated, order preserved — the tie-break priority */
    private readonly array $priority;

    /**
     * @param  list<string>  $acceptedExtensions  order is the tie-break priority at equal width; default is the full E-09 list
     */
    public function __construct(array $acceptedExtensions = self::DEFAULT_ACCEPTED_EXTENSIONS)
    {
        $this->acceptedExtensions = $acceptedExtensions;

        $priority = [];
        foreach ($acceptedExtensions as $ext) {
            $normalised = $this->normalise($ext);
            if (! in_array($normalised, $priority, true)) {
                $priority[] = $normalised;
            }
        }
        $this->priority = $priority;
    }

    /**
     * @param  list<string>  $paths  every candidate file for one legacy image id (`LegacyImageDerivativeLocator::locate()`'s per-id list)
     */
    public function pickWidest(array $paths): ?LegacyDerivativeSelection
    {
        $candidates = $this->decodeCandidates($paths);

        if ($candidates === []) {
            return null;
        }

        $maxWidth = max(array_column($candidates, 'width'));
        $atMaxWidth = array_values(array_filter($candidates, fn (array $c) => $c['width'] === $maxWidth));

        $pool = $atMaxWidth;
        foreach ($this->priority as $extKey) {
            $matching = array_values(array_filter($atMaxWidth, fn (array $c) => $c['ext'] === $extKey));
            if ($matching !== []) {
                $pool = $matching;
                break;
            }
        }

        // Multiple files can tie on both width and format (the
        // `prokat-palatka-alfa2` case above: six identical-content jpgs at
        // 532px). Sorting by path keeps the pick deterministic across runs
        // — required for idempotency, since the picked path becomes part of
        // `catalogue_images.path`.
        usort($pool, fn (array $a, array $b) => $a['path'] <=> $b['path']);

        $chosen = $pool[0];

        return new LegacyDerivativeSelection(
            path: $chosen['path'],
            width: $chosen['width'],
            height: $chosen['height'],
            ext: $chosen['ext'],
            size: (int) filesize($chosen['path']),
            isAnimatedGif: $chosen['ext'] === 'gif' && $this->isAnimatedGif($chosen['path']),
        );
    }

    /**
     * Human-readable reason `pickWidest()` would return (or did return)
     * `null` for the given candidate list — E-09: "рядок, для якого не
     * знайшлося придатної копії, звітується з legacy_id і причиною," not
     * just counted into a total that only a diff would explain.
     *
     * @param  list<string>  $paths
     */
    public function describeRejection(array $paths): string
    {
        if ($paths === []) {
            return 'жодного файла-копії на диску';
        }

        if ($this->decodeCandidates($paths) !== []) {
            // Should not happen if this is called only after pickWidest()
            // returned null for the same $paths, but stay honest rather
            // than assume the caller's discipline.
            return 'джерело знайдено — причина не застосовується';
        }

        $extensions = array_values(array_unique(array_map(
            fn (string $path) => strtolower(pathinfo($path, PATHINFO_EXTENSION)),
            $paths,
        )));
        sort($extensions);

        return sprintf(
            '%d файл(ів) на диску, жоден не підходить (розширення: %s; прийнятні: %s)',
            count($paths),
            implode(', ', $extensions),
            implode(', ', $this->acceptedExtensions),
        );
    }

    /**
     * @param  list<string>  $paths
     * @return list<array{path: string, width: int, height: int, ext: string}>
     */
    private function decodeCandidates(array $paths): array
    {
        $candidates = [];

        foreach ($paths as $path) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (! in_array($ext, $this->acceptedExtensions, true)) {
                continue;
            }

            $size = @getimagesize($path);
            if ($size === false) {
                continue;
            }

            $candidates[] = [
                'path' => $path,
                'width' => (int) $size[0],
                'height' => (int) $size[1],
                'ext' => $this->normalise($ext),
            ];
        }

        return $candidates;
    }

    // jpeg normalised to jpg — same extension legacy's own `ext` column
    // uses for the format, and what ImageDerivativeService names its own
    // jpeg derivatives with.
    private function normalise(string $ext): string
    {
        return $ext === 'jpeg' ? 'jpg' : $ext;
    }

    /**
     * Simple heuristic, not a full GIF parser: a static GIF has exactly one
     * image block; an animated one has a Graphic Control Extension
     * (`0x21 0xF9 0x04`) preceding each frame, so more than one occurrence
     * means more than one frame. GD's own decoders
     * (`imagecreatefromstring`/`imagecreatefromgif`) only ever read the
     * first frame regardless, so this does not change what gets encoded —
     * it exists purely so an animated source is *named*, not silently
     * reduced to a still, per the card: "якщо колись трапиться анімований
     * GIF — береться перший кадр, legacy_id іде у звіт. Падати через це не
     * треба." None of the 9 real GIF-sourced rows measured 2026-09-25 are
     * animated (all 400×320 stills), so this path is untested against real
     * data — only against a synthetic fixture.
     */
    private function isAnimatedGif(string $path): bool
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            return false;
        }

        return substr_count($bytes, "\x21\xF9\x04") > 1;
    }
}

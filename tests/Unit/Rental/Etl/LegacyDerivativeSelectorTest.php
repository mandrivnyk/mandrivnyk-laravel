<?php

namespace Tests\Unit\Rental\Etl;

use App\Modules\Rental\Etl\LegacyDerivativeSelector;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * docs/tasks/E-08-images-from-derivatives.md: "порівнюй за шириною, а не за
 * розміром файлу ... беремо jpg або webp — що ширше; якщо ширини рівні,
 * jpg," extended by docs/tasks/E-09-images-small-and-gif.md: the accepted
 * list widens to jpg/jpeg/webp/png/gif, same tie-break order. Real small
 * images (GD-generated), no connection to the legacy database or mount
 * (CLAUDE.md: "Тести не ходять у легасі-базу").
 */
class LegacyDerivativeSelectorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/e08-selector-'.Str::random(12);
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->dir}/*") as $file) {
            unlink($file);
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    private function jpeg(string $name, int $width, ?int $height = null): string
    {
        $height ??= $width;
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 90, 140, 200));
        $path = "{$this->dir}/{$name}";
        imagejpeg($image, $path);
        imagedestroy($image);

        return $path;
    }

    private function webp(string $name, int $width, ?int $height = null): string
    {
        $height ??= $width;
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 90, 140));
        $path = "{$this->dir}/{$name}";
        imagewebp($image, $path);
        imagedestroy($image);

        return $path;
    }

    private function gif(string $name, int $width, ?int $height = null): string
    {
        $height ??= $width;
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 140, 200, 90));
        $path = "{$this->dir}/{$name}";
        imagegif($image, $path);
        imagedestroy($image);

        return $path;
    }

    private function png(string $name, int $width, ?int $height = null): string
    {
        $height ??= $width;
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 90, 200, 140));
        $path = "{$this->dir}/{$name}";
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }

    /**
     * A GIF `getimagesize()` reads fine (real GD-encoded static frame) with
     * two Graphic Control Extension markers (`0x21 0xF9 0x04`) appended
     * after the trailer — the exact byte pattern
     * `LegacyDerivativeSelector::isAnimatedGif()` counts. GD's own
     * `imagegif()` does not write a GCE block for a plain static image at
     * all (confirmed empirically: zero occurrences), and this container has
     * no way to *encode* a real multi-frame GIF, so this fixture tests the
     * heuristic directly rather than round-tripping through a real
     * animation — it is not claiming to be a byte-valid animated GIF, only
     * to carry the marker the detector looks for (CLAUDE.md: "тести на
     * фікстурі").
     */
    private function twoFrameGif(string $name, int $width, ?int $height = null): string
    {
        $height ??= $width;
        $path = "{$this->dir}/{$name}";

        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 140, 200, 90));
        ob_start();
        imagegif($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        $gce = "\x21\xF9\x04\x00\x00\x00\x00\x00";
        file_put_contents($path, $bytes.$gce.$gce);

        return $path;
    }

    public function test_it_picks_the_widest_candidate_measured_from_the_actual_file(): void
    {
        $narrow = $this->jpeg('a.320.jpg', 320);
        $wide = $this->jpeg('b.970.jpg', 750);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$narrow, $wide]);

        $this->assertNotNull($selection);
        $this->assertSame($wide, $selection->path);
        $this->assertSame(750, $selection->width);
    }

    /**
     * The exact case measured against the real mirror 2026-09-25
     * (`prokat-palatka-alfa2`, product 356): a resize target named "970"
     * decodes to the same true pixel width as a differently-named "750x0"
     * file, because the source was already narrower than every configured
     * target. A filename-based guess would pick whichever name looks
     * biggest; only measuring the file gets this right.
     */
    public function test_filename_size_hints_are_ignored_in_favour_of_the_decoded_width(): void
    {
        // "970" in the name, but only 400px wide in reality.
        $misleadingName = $this->jpeg('photo.970.jpg', 400);
        // "250" in the name, but actually wider.
        $trueWidest = $this->jpeg('photo.250.jpg', 600);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$misleadingName, $trueWidest]);

        $this->assertSame($trueWidest, $selection->path);
        $this->assertSame(600, $selection->width);
    }

    public function test_a_wider_webp_beats_a_narrower_jpg(): void
    {
        $jpg = $this->jpeg('a.320.jpg', 320);
        $webp = $this->webp('b.400.webp', 400);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$jpg, $webp]);

        $this->assertSame($webp, $selection->path);
        $this->assertSame('webp', $selection->ext);
    }

    public function test_jpg_wins_a_tie_at_the_same_width(): void
    {
        $jpg = $this->jpeg('a.400.jpg', 400);
        $webp = $this->webp('b.400.webp', 400);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$webp, $jpg]);

        $this->assertSame($jpg, $selection->path);
        $this->assertSame('jpg', $selection->ext);
    }

    /**
     * E-09: GIF is now an accepted source format — 9 rows measured against
     * the real mirror 2026-09-25 have only GIF copies (static, sizing
     * diagrams and product shots) and would otherwise stay lost forever.
     */
    public function test_a_gif_only_candidate_is_now_accepted(): void
    {
        $gif = $this->gif('a.970.gif', 900);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$gif]);

        $this->assertNotNull($selection);
        $this->assertSame($gif, $selection->path);
        $this->assertSame('gif', $selection->ext);
        $this->assertSame(900, $selection->width);
        $this->assertFalse($selection->isAnimatedGif);
    }

    /**
     * E-09: "порядок при рівних ширинах: jpg/jpeg, потім webp, потім png,
     * потім gif — попередній вибір на користь jpg лишається чинним."
     */
    public function test_png_beats_gif_at_the_same_width(): void
    {
        $png = $this->png('a.400.png', 400);
        $gif = $this->gif('b.400.gif', 400);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$gif, $png]);

        $this->assertSame($png, $selection->path);
        $this->assertSame('png', $selection->ext);
    }

    public function test_webp_beats_png_at_the_same_width(): void
    {
        $webp = $this->webp('a.400.webp', 400);
        $png = $this->png('b.400.png', 400);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$png, $webp]);

        $this->assertSame($webp, $selection->path);
        $this->assertSame('webp', $selection->ext);
    }

    /**
     * A wider gif still beats a narrower jpg/webp/png — width is compared
     * before format priority, same rule E-08 already established for
     * jpg vs webp.
     */
    public function test_a_wider_gif_beats_a_narrower_jpg(): void
    {
        $jpg = $this->jpeg('a.320.jpg', 320);
        $gif = $this->gif('b.500.gif', 500);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$jpg, $gif]);

        $this->assertSame($gif, $selection->path);
        $this->assertSame('gif', $selection->ext);
    }

    /**
     * E-09, "Готово, коли": "звірка вміє не зійтися на новому правилі:
     * тимчасово звузь список розширень і покажи, що пропущений рядок
     * названо за legacy_id" — this is the unit underneath that: a selector
     * built with a narrower accepted list must reject a format the default
     * one accepts.
     */
    public function test_a_narrowed_accepted_list_rejects_a_format_the_default_list_accepts(): void
    {
        $gif = $this->gif('a.970.gif', 900);

        $selector = new LegacyDerivativeSelector(['jpg', 'jpeg', 'webp']);

        $this->assertNull($selector->pickWidest([$gif]));
    }

    public function test_describe_rejection_names_the_extensions_found_and_accepted(): void
    {
        $gif = $this->gif('a.970.gif', 900);

        $selector = new LegacyDerivativeSelector(['jpg', 'jpeg', 'webp']);

        $reason = $selector->describeRejection([$gif]);

        $this->assertStringContainsString('gif', $reason);
        $this->assertStringContainsString('jpg', $reason);
    }

    public function test_describe_rejection_for_an_empty_candidate_list_says_so(): void
    {
        $reason = (new LegacyDerivativeSelector)->describeRejection([]);

        $this->assertStringContainsString('диску', $reason);
    }

    /**
     * E-09: "якщо колись трапиться анімований GIF — береться перший кадр,
     * legacy_id іде у звіт." The selection itself must not fail or change
     * shape — only `isAnimatedGif` flips.
     */
    public function test_a_multi_frame_gif_is_selected_normally_but_flagged_as_animated(): void
    {
        $gif = $this->twoFrameGif('a.animated.gif', 300);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$gif]);

        $this->assertNotNull($selection);
        $this->assertSame('gif', $selection->ext);
        $this->assertTrue($selection->isAnimatedGif);
    }

    public function test_a_static_gif_is_not_flagged_as_animated(): void
    {
        $gif = $this->gif('a.static.gif', 300);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$gif]);

        $this->assertFalse($selection->isAnimatedGif);
    }

    public function test_animated_flag_is_false_for_non_gif_formats(): void
    {
        $jpg = $this->jpeg('a.jpg', 300);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$jpg]);

        $this->assertFalse($selection->isAnimatedGif);
    }

    public function test_an_empty_candidate_list_yields_no_selection(): void
    {
        $this->assertNull((new LegacyDerivativeSelector)->pickWidest([]));
    }

    public function test_size_is_the_real_byte_size_of_the_chosen_file_on_disk(): void
    {
        $path = $this->jpeg('a.400.jpg', 400);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$path]);

        $this->assertSame(filesize($path), $selection->size);
    }

    public function test_the_pick_among_identical_ties_is_deterministic_across_calls(): void
    {
        // Same width, same format, different paths — the exact
        // `prokat-palatka-alfa2` shape (six same-content jpgs at 532px).
        $first = $this->jpeg('z.jpg', 400);
        $second = $this->jpeg('a.jpg', 400);

        $selector = new LegacyDerivativeSelector;
        $pick1 = $selector->pickWidest([$first, $second]);
        $pick2 = $selector->pickWidest([$second, $first]);

        $this->assertSame($pick1->path, $pick2->path, 'the pick must not depend on input order');
    }
}

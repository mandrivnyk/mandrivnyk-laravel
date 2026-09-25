<?php

namespace Tests\Unit\Rental\Etl;

use App\Modules\Rental\Etl\LegacyDerivativeSelector;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * docs/tasks/E-08-images-from-derivatives.md: "порівнюй за шириною, а не за
 * розміром файлу ... беремо jpg або webp — що ширше; якщо ширини рівні,
 * jpg." Real small images (GD-generated), no connection to the legacy
 * database or mount (CLAUDE.md: "Тести не ходять у легасі-базу").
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

    public function test_gif_candidates_are_not_accepted(): void
    {
        $gif = $this->gif('a.970.gif', 900);

        $selection = (new LegacyDerivativeSelector)->pickWidest([$gif]);

        $this->assertNull($selection);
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

<?php

namespace Tests\Unit\Rental\Etl;

use App\Modules\Rental\Etl\LegacyImageDerivativeLocator;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * docs/tasks/E-08-images-from-derivatives.md. A real throwaway temp
 * directory stands in for `wa-data/public/shop/products` — no connection to
 * the real legacy mount (CLAUDE.md: "Легасі-файли тільки на читання").
 */
class LegacyImageDerivativeLocatorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/e08-derivative-locator-'.Str::random(12);
        mkdir($this->root, 0777, true);
    }

    /**
     * P-157: `$this->root` is assigned only after `parent::setUp()`, and
     * parent::setUp() boots the application (which installs Laravel's error and
     * exception handlers) and then talks to the database. When that fails,
     * PHPUnit still calls tearDown(); reading the never-assigned `$root` threw
     * there, `parent::tearDown()` was skipped, and the handlers Laravel removes
     * in it stayed installed ("did not remove its own exception handlers").
     * The parent teardown therefore runs in `finally`, and `$root` is guarded.
     */
    protected function tearDown(): void
    {
        try {
            if (isset($this->root)) {
                $this->removeDirectory($this->root);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = "{$dir}/{$item}";
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function putFile(string $relativePath): void
    {
        $full = "{$this->root}/{$relativePath}";
        @mkdir(dirname($full), 0777, true);
        file_put_contents($full, 'x');
    }

    public function test_it_collects_every_file_under_a_numeric_images_subdirectory(): void
    {
        // The real shape confirmed 2026-09-25: 17-21 files per image id.
        $this->putFile('56/03/356/images/2247/prokat-palatka-alfa2.970.jpg');
        $this->putFile('56/03/356/images/2247/prokat-palatka-alfa2.750x0.jpg');
        $this->putFile('56/03/356/images/2247/prokat-palatka-alfa2.970.webp');

        $map = (new LegacyImageDerivativeLocator($this->root))->locate();

        $this->assertArrayHasKey(2247, $map);
        $this->assertCount(3, $map[2247]);
    }

    public function test_it_keeps_candidates_for_different_image_ids_separate(): void
    {
        $this->putFile('00/01/100/images/2000/a.320.jpg');
        $this->putFile('00/02/200/images/2001/b.320.jpg');

        $map = (new LegacyImageDerivativeLocator($this->root))->locate();

        $keys = array_keys($map);
        sort($keys);
        $this->assertSame([2000, 2001], $keys);
        $this->assertCount(1, $map[2000]);
        $this->assertCount(1, $map[2001]);
    }

    /**
     * Confirmed empirically against the real mount 2026-09-25: a sibling
     * `video/` directory at the same depth holds per-product video
     * thumbnails that are not namespaced by image id — must not be picked
     * up as if `video` were a numeric image id.
     */
    public function test_it_ignores_the_sibling_video_directory(): void
    {
        $this->putFile('01/03/301/video/96x96.jpg');
        $this->putFile('01/03/301/video/96x96@2x.jpg');

        $map = (new LegacyImageDerivativeLocator($this->root))->locate();

        $this->assertSame([], $map);
    }

    public function test_it_ignores_a_non_numeric_directory_directly_under_images(): void
    {
        // Should not happen in practice, but the locator must not silently
        // misinterpret a non-numeric name as an image id.
        $this->putFile('01/03/301/images/not-a-number/a.jpg');

        $map = (new LegacyImageDerivativeLocator($this->root))->locate();

        $this->assertSame([], $map);
    }

    public function test_an_image_id_with_no_directory_is_simply_absent_from_the_map(): void
    {
        $this->putFile('00/01/100/images/2000/a.320.jpg');

        $map = (new LegacyImageDerivativeLocator($this->root))->locate();

        $this->assertArrayNotHasKey(9999, $map);
    }

    public function test_it_throws_when_the_root_does_not_exist(): void
    {
        $this->expectException(RuntimeException::class);

        (new LegacyImageDerivativeLocator($this->root.'/does-not-exist'))->locate();
    }
}

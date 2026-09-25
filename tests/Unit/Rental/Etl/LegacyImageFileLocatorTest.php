<?php

namespace Tests\Unit\Rental\Etl;

use App\Modules\Rental\Etl\LegacyImageFileLocator;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * docs/tasks/E-07-product-images-etl.md: "Не відновлюй схему каталогів
 * `<a>/<b>` формулою. Просто пройди теку protected один раз і збудуй мапу
 * image_id → шлях за префіксом імені файлу." A real throwaway temp
 * directory stands in for `wa-data/protected/shop/products` — no connection
 * to the real legacy mount (CLAUDE.md: "Легасі-файли тільки на читання").
 */
class LegacyImageFileLocatorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/e07-locator-'.Str::random(12);
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);

        parent::tearDown();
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

    public function test_it_finds_a_file_by_the_numeric_prefix_of_its_name(): void
    {
        // Deliberately *not* the `<a>/<b>` bucket a naive reader would
        // guess (E-07's own warning: "для товару 300 шлях 00/03/300, а не
        // 00/00/300") — the locator must not care what the directory is
        // named at all.
        $this->putFile('99/99/300/images/1886.osprey_KESTREL_68_JUNGLE_1.jpg');

        $map = (new LegacyImageFileLocator($this->root))->locate();

        $this->assertArrayHasKey(1886, $map);
        $this->assertStringEndsWith('1886.osprey_KESTREL_68_JUNGLE_1.jpg', $map[1886]);
    }

    public function test_it_ignores_files_outside_an_images_directory(): void
    {
        // Confirmed empirically against the real mount 2026-09-25:
        // <product>/sku_file/<n>.<ext> is an unrelated per-SKU attachment
        // whose numeric ids collide with real image ids (id 1522 names both
        // a sku_file and a real product photo for different products).
        $this->putFile('01/02/201/sku_file/1522.jpg');
        $this->putFile('01/02/201/video.jpg');

        $map = (new LegacyImageFileLocator($this->root))->locate();

        $this->assertSame([], $map);
    }

    public function test_a_real_image_is_found_even_when_a_colliding_id_exists_outside_images(): void
    {
        // The exact collision measured 2026-09-25: image_id 1522 exists
        // both as a real photo (in images/) and as an unrelated sku_file
        // (outside it). The locator must resolve to the real photo.
        $this->putFile('32/02/232/sku_file/1522.jpg');
        $this->putFile('01/02/201/images/1522.IMG_20190201_123731.jpg');

        $map = (new LegacyImageFileLocator($this->root))->locate();

        $this->assertCount(1, $map);
        $this->assertStringContainsString('IMG_20190201_123731.jpg', $map[1522]);
    }

    public function test_it_finds_every_file_across_multiple_products_in_one_pass(): void
    {
        $this->putFile('00/01/100/images/2000.a.jpg');
        $this->putFile('00/02/200/images/2001.b.jpg');
        $this->putFile('00/03/300/images/2002.c.jpg');

        $map = (new LegacyImageFileLocator($this->root))->locate();

        // Filesystem iteration order is not guaranteed, only that all three
        // ids were found — sort before comparing.
        $keys = array_keys($map);
        sort($keys);
        $this->assertSame([2000, 2001, 2002], $keys);
    }

    public function test_a_legacy_id_with_no_file_is_simply_absent_from_the_map(): void
    {
        $this->putFile('00/01/100/images/2000.a.jpg');

        $map = (new LegacyImageFileLocator($this->root))->locate();

        $this->assertArrayNotHasKey(9999, $map);
    }

    public function test_it_throws_when_the_root_does_not_exist(): void
    {
        $this->expectException(RuntimeException::class);

        (new LegacyImageFileLocator($this->root.'/does-not-exist'))->locate();
    }
}

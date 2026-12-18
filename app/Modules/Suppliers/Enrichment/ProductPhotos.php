<?php

namespace App\Modules\Suppliers\Enrichment;

use App\Modules\Rental\Images\GalleryEditor;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * P-682: the photos of a supplier row go into the product's own gallery - the file is DOWNLOADED and stored
 * by {@see GalleryEditor} like a hand upload, never linked to the supplier's host. One photo that does not
 * come (a status, a body that is not an image, a timeout) is skipped and counted, the rest are kept.
 */
class ProductPhotos
{
    public const MAX_BYTES = 20971520; // 20 MB for one photo

    public function __construct(private readonly GalleryEditor $gallery) {}

    /**
     * @param  list<string>  $urls
     * @return array{saved: int, failed: int}
     */
    public function attach(CatalogueProduct $product, array $urls): array
    {
        $saved = 0;
        $failed = 0;

        foreach ($urls as $url) {
            $temporary = null;
            try {
                $response = Http::connectTimeout(10)->timeout(60)->get($url);
                $body = $response->successful() ? $response->body() : '';
                if ($body === '' || strlen($body) > self::MAX_BYTES || @getimagesizefromstring($body) === false) {
                    $failed++;

                    continue;
                }

                $temporary = tempnam(sys_get_temp_dir(), 'p682');
                file_put_contents($temporary, $body);
                $name = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'photo.jpg';
                $this->gallery->addImage($product, new UploadedFile($temporary, $name, null, null, true));
                $saved++;
            } catch (Throwable) {
                $failed++;
            } finally {
                if ($temporary !== null && is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        }

        return ['saved' => $saved, 'failed' => $failed];
    }
}

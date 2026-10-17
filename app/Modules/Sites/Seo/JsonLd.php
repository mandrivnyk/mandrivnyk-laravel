<?php

namespace App\Modules\Sites\Seo;

/**
 * P-315: how a structured-data block becomes the text inside `<script type="application/ld+json">`.
 *
 * `JSON_HEX_TAG` turns `<` and `>` into escapes, so no value (a product name, a description) can
 * close the script element; the other flags keep Cyrillic and slashes readable. One place, so the
 * organisation block of the landings (P-321) and the blocks of the catalogue pages print alike.
 */
final class JsonLd
{
    /** @param  array<string, mixed>  $block */
    public static function encode(array $block): string
    {
        return (string) json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_PRETTY_PRINT);
    }
}

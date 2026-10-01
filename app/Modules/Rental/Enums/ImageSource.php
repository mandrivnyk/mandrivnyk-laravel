<?php

namespace App\Modules\Rental\Enums;

/**
 * P-56: which legacy table an image id in `catalogue_image_removals.legacy_id`
 * belongs to. Each source has its own id space, so an id means nothing
 * without it. Stored as a plain varchar(16), no DB enum.
 */
enum ImageSource: string
{
    /** `shop_product_images` */
    case Product = 'product';

    /** `shop_wmimageincat_images` */
    case Category = 'category';
}

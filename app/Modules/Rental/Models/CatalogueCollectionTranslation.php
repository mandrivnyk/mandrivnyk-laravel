<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** docs/tasks/P-309-collections-and-related-products.md. The source has Russian names only. */
#[Fillable(['catalogue_collection_id', 'locale', 'name'])]
class CatalogueCollectionTranslation extends Model {}

<?php

namespace App\Modules\Customers\Models;

use App\Modules\Customers\Enums\ClientSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/architecture/clients-schema.md, "client_legacy_links" (P-54). */
#[Fillable(['client_id', 'source', 'legacy_contact_id'])]
class ClientLegacyLink extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'source' => ClientSource::class,
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}

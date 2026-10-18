<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Delivery\NovaPoshta\Directory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * P-343: the two lists the delivery step of the checkout asks for as the visitor types - cities by their first
 * letters, and the branches of a city. They answer from OUR tables ({@see Directory}); nothing here, or in what it
 * calls, reaches the carrier's server (NovaPoshtaDirectoryIsNeverAskedOnAPageTest). With no fresh directory they
 * answer an empty list, and the page never offers them (the delivery step is built without the lists then).
 *
 * No session, no cookie, and nothing of the fleet: the answer depends on the question alone.
 */
class NovaPoshtaController
{
    public function cities(Request $request, Directory $directory): JsonResponse
    {
        return $this->answer($directory->cities((string) $request->query('q')));
    }

    public function branches(Request $request, Directory $directory): JsonResponse
    {
        return $this->answer($directory->branches((string) $request->query('city')));
    }

    /** @param list<array<string, mixed>> $data */
    private function answer(array $data): JsonResponse
    {
        return response()->json(['data' => $data], 200, ['X-Robots-Tag' => 'noindex', 'Cache-Control' => 'public, max-age=300'], JSON_UNESCAPED_UNICODE);
    }
}

<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class HomeController extends StorefrontController
{
    public function __invoke(Request $request): Response
    {
        return $this->page($request, 'sites.prokat.home', '', []);
    }
}

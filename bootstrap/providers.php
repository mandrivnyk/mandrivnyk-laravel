<?php

use App\Modules\Sites\SitesServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;

return [
    AppServiceProvider::class,
    SitesServiceProvider::class,
    AdminPanelProvider::class,
];

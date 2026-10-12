<?php

return [
    // P-237: the time zone of the rental point (one point, ADR 0012). It is the zone the people at the desk read their
    // clock in, and the zone "today" is counted in. It is NOT `app.timezone`: that one stays UTC because Laravel also
    // uses it to write timestamps, and thousands of rows are already stored in UTC. Read it only through
    // {@see \App\Modules\Rental\ShopTime}.
    'timezone' => 'Europe/Kyiv',
];

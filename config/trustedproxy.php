<?php

/**
 * P-442: whose `X-Forwarded-*` headers the application believes.
 *
 * Nobody, until the server's `.env` names the proxy: an empty `TRUSTED_PROXIES` leaves the framework as it was
 * (the scheme is what the socket says, i.e. http). The value is a comma-separated list of addresses or CIDR
 * blocks of the machine that terminates TLS, AS THE APPLICATION CONTAINER SEES IT (the `REMOTE_ADDR` of the
 * proxy's request - not the public address). The wildcards `*` and `**` are refused here: they make any caller
 * a proxy, so anybody could print `https` or another host into a signed link. See docs/deployment.md, section 8.
 *
 * Only the headers that are needed are believed (bootstrap/app.php): the scheme, the port and the client address (the throttle of
 * the account forms counts by it; without it every visitor would share the proxy's address). `X-Forwarded-Host`
 * is deliberately not believed: the proxy passes `Host` on, and the storefront is picked by it.
 */
$proxies = array_values(array_filter(
    array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
    fn (string $item) => $item !== '' && ! str_contains($item, '*'),
));

return [
    'proxies' => $proxies,
];

<?php

/* Custom domain mapping (Enterprise). Secrets come from the environment. */
return [
    // CNAME target the tenant points their domain at. Null = the tenant's own platform host, "{subdomain}.{root_domain}".
    'cname_target' => env('DOMAINS_CNAME_TARGET'),

    // TXT record proving control of the domain: "_butter-verify.<domain>" = "butter-verify=<token>".
    'verify_label' => '_butter-verify',

    // Unverified requests are removed after this many days so nobody can squat on a name forever.
    'pending_ttl_days' => 7,

    // Shared secret Caddy's on-demand TLS `ask` URL carries (?key=). Unset = the endpoint refuses everything.
    'tls_check_key' => env('DOMAINS_TLS_CHECK_KEY'),

    // Seconds to wait for the first HTTPS handshake that triggers certificate issuance.
    'warmup_timeout' => 25,
];

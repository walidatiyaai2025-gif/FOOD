<?php

/*
 * Ed25519 public key (base64) that authorizes bundled dependency runtimes.
 * Public material only; the private key lives exclusively in the GitHub
 * Actions secret FOODEX_RUNTIME_SIGNING_KEY. An empty key disables activation
 * (the legacy vendor/ runtime keeps serving).
 */

return [
    'public_key' => env('FOODEX_RUNTIME_TRUST_PUBKEY', ''),
    'allow_activation' => (bool) env('FOODEX_ALLOW_RUNTIME_ACTIVATION', true),
];

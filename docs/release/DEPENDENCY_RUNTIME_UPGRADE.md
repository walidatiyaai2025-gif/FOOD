# Dependency runtime upgrade (1.0.129)

## Trust chain (reused, no new keys or secrets)
The installed v1.0.128 updater has no public-key verifier: `UpdatePackageValidator` authenticates a package by `hash_equals` against the SHA-256 the authorized operator (Gate `system.update`) supplies from the published release, and Release Factory signs the ZIP with Sigstore build provenance (`actions/attest-build-provenance`, keyless OIDC). A separate Ed25519 key would add nothing: its public key could only reach a 1.0.128 server inside that same hash-authenticated ZIP, so its trust root would be identical. 1.0.129 therefore reuses the existing chain:

1. `runtime.lock.json` (per-file SHA-256, packages, platform) ships inside the attested, hash-verified ZIP.
2. Activation runs only during an in-progress `UpdateHistory` run for 1.0.129; the pointer records that run's package SHA-256.
3. Every runtime file is re-hashed before activation; fresh-process Laravel + PDF + QR probes run before and after the atomic switch.

## Recovery
Pointer backup + atomic rename; failed post-switch probe restores the previous pointer; mismatched or missing pointer falls back to legacy `vendor/`; `FOODEX_FORCE_LEGACY_VENDOR=1` emergency override; `vendor/` is never modified. If the 1.0.128 health check fails, its own file/database rollback applies and the selector falls back automatically.

## Acceptance
`scripts/ci-129-upgrade.sh` drives the real v1.0.128 `UpdateManager` on MySQL in Release Factory.

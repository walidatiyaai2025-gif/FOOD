# Dependency runtime upgrade (1.0.129)

## Authentication (GitHub Sigstore keyless, no manual keys)
Release Factory attests `backend/deps-1.0.129/runtime.lock.json` with `actions/attest-build-provenance` before building the Update ZIP, embeds the Sigstore bundle (`runtime.lock.sigstore.json`) and the Sigstore trusted root (`gh attestation trusted-root`, `sigstore-trusted-root.jsonl`), verifies it with `gh attestation verify`, then attests and verifies the Update ZIP, Setup ZIP and APKs before publishing.

On the server, `SigstoreBundleVerifier` checks the DSSE signature, Fulcio chain at the Rekor integrated time, GitHub Actions OIDC issuer, the exact signer identity `https://<scrubbed-url-domain>/walidatiyaai2025-gif/FOOD/.github/workflows/release-factory.yml@refs/heads/main%60, SLSA predicate and the lock digest. SHA-256 alone is never treated as authentication; it is only used for file integrity against the authenticated lock.

## Trust bootstrap for installed 1.0.128 servers
1.0.128 has no signature verifier, so the 1.0.129 verifier and its trust root arrive inside the package being installed. Trust bootstrap is therefore anchored by: (1) the operator verifying `FOODEX-Update-v1.0.129.zip` with `gh attestation verify` (published in the release notes) before upload, (2) the installed updater's authorized Dashboard flow and digest check, and (3) Release Factory refusing to publish unless the Sigstore verification and the real 128 -> 129 acceptance pass. From 1.0.129 onward, the installed verifier and trust root are available to authenticate subsequent packages.

## Fail-closed selection and rollback
- Activation failure throws, so the installed updater rolls back files and database; the pointer is removed first.
- The pointer is bound to the installed `VERSION`; after an updater file rollback to 1.0.128, legacy `vendor/` (which matches that code) is used.
- An activated 1.0.129 with a missing/corrupt pointer refuses to boot instead of loading incompatible dependencies. `FOODEX_FORCE_LEGACY_VENDOR=1` is an explicit emergency override.

## Acceptance
`scripts/ci-129-upgrade.sh` drives the real v1.0.128 `UpdateManager` on MySQL in Release Factory.

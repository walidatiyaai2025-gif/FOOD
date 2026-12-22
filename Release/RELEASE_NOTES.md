# FOODEX 1.0.129 — Bundled Dependency Runtime — Release Notes

## Release identity
- Laravel Dashboard/backend: `1.0.129`.
- Customer, Driver and Van Android apps: `1.0.129+129`.
- Upgrade path: installed `1.0.128` Dashboards via the existing Dashboard updater. Arkan synchronization and imports remain disabled.

## Changes
- Production Composer dependencies, PDF fonts and QR libraries are built on GitHub-hosted runners and shipped as `backend/deps-1.0.129/`; `vendor/` is never modified.
- The runtime lock is signed with GitHub Sigstore keyless build provenance. Activation verifies the DSSE signature, Fulcio certificate chain, GitHub Actions OIDC issuer, the exact Release Factory workflow identity on `main`, and the lock digest, then re-hashes every runtime file.
- Activation runs only inside an authorized, in-progress Dashboard update for 1.0.129. Any verification or health failure fails the update so the installed updater performs its file and database rollback; the activation pointer is removed.
- No silent fallback: an installed 1.0.129 with a missing or corrupt runtime pointer refuses to boot instead of loading incompatible 1.0.128 dependencies (`FOODEX_FORCE_LEGACY_VENDOR=1` is an explicit emergency override only).

## Verification before upload
`gh attestation verify FOODEX-Update-v1.0.129.zip --repo walidatiyaai2025-gif/FOOD --signer-workflow walidatiyaai2025-gif/FOOD/.github/workflows/release-factory.yml`

## Safety and required proof
- No main merge or publication before required exact-head checks and independent review.
- Fresh install from Setup ZIP, actual 1.0.128 to 1.0.129 Dashboard upgrade, tamper refusal and rollback are executed in Release Factory.
- APKs, Setup ZIP, Update ZIP and provenance share one verified source SHA.

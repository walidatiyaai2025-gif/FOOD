# FOODEX 1.0.129 Update Notes

- Ships production Composer dependencies as a staged runtime in `backend/deps-1.0.129/` because the installed 1.0.128 updater protects `vendor/`.
- Authenticated by the existing release trust chain: Sigstore build provenance on the Update ZIP plus the SHA-256 enforced by the installed 1.0.128 updater. No new signing keys, secrets or server configuration.
- `vendor/` is never modified. The new runtime is activated only during an authorized Dashboard update for 1.0.129, after per-file SHA-256 integrity, PHP platform checks and a fresh-process Laravel + PDF + QR probe.
- Activation pointer swap is atomic with backup; a failing post-swap probe restores the previous runtime. On an activated 1.0.129 install a corrupt or missing pointer fails closed instead of silently falling back to the legacy `vendor/`; restored 1.0.128 code uses its matching legacy `vendor/`.
- If activation is refused, the update is rolled back completely (files, database, VERSION and activation pointer); status is written to `storage/app/system/dependency-runtime-status.json`.
- Upgrade acceptance starts from the published `FOODEX-Setup-v1.0.128.zip` with its originally shipped dependencies and runs its own Dashboard UpdateManager; Composer is never run against 1.0.128.
- No production Composer, SSH or terminal commands are required.
- Arkan synchronization and imports remain disabled.
- Customer, Driver and Van apps synchronized at 1.0.129+129.

- Dashboard upgrades authenticate the complete staged runtime **before any 1.0.129 schema migration**; rejected unsigned/tampered packages cannot leave Arkan DDL behind on the installed 1.0.128 MySQL updater.

- The 1.0.129 staged Composer runtime includes PDF fonts (core Helvetica and Arabic-capable DejaVu families, `target/fonts/<family>/`) generated during CI before its signed runtime lock is created; Dashboard updates run without Composer on the production server.

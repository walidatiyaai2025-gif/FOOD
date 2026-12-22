# FOODEX 1.0.129 Update Notes

- Ships production Composer dependencies as a staged runtime in `backend/deps-1.0.129/` because the installed 1.0.128 updater protects `vendor/`.
- Authenticated by the existing release trust chain: Sigstore build provenance on the Update ZIP plus the SHA-256 enforced by the installed 1.0.128 updater. No new signing keys, secrets or server configuration.
- `vendor/` is never modified. The new runtime is activated only during an authorized Dashboard update for 1.0.129, after per-file SHA-256 integrity, PHP platform checks and a fresh-process Laravel + PDF + QR probe.
- Activation pointer swap is atomic with backup; a failing post-swap probe restores the previous runtime. Corrupt or missing state falls back to legacy `vendor/`.
- If activation is refused, the update still completes on the legacy runtime; status is written to `storage/app/system/dependency-runtime-status.json`.
- No production Composer, SSH or terminal commands are required.
- Arkan synchronization and imports remain disabled.
- Customer, Driver and Van apps synchronized at 1.0.129+129.

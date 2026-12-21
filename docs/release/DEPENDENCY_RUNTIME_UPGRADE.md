# Dependency runtime upgrade (1.0.129)

| Stage | Mechanism |
|---|---|
| Build | `scripts/stage-dependency-runtime.py` (GitHub-hosted runner) installs `--no-dev` deps into `backend/deps-<v>/`, writes `runtime.lock.json` (file hashes, packages, PHP/ext platform) and signs it with secret `FOODEX_RUNTIME_SIGNING_KEY`. |
| Trust | Public key from `FOODEX_RUNTIME_TRUST_PUBKEY` (`config/foodex_runtime_trust.php`). Empty key = activation refused. |
| Delivery | Normal Dashboard Update ZIP; no `vendor/` paths, compatible with the 1.0.128 updater. |
| Activation | Migration `2026_12_21_090000_activate_bundled_dependency_runtime` inside the updater's rollback envelope. |
| Selection | `bootstrap/foodex-autoload.php` used by `public/index.php` and `artisan`; verifies pointer lock hash, sets `COMPOSER_VENDOR_DIR`, else legacy `vendor/`. |
| Recovery | Pointer backup + atomic rename; post-swap probe failure restores previous; `FOODEX_FORCE_LEGACY_VENDOR=1` emergency override; `migrate:rollback` removes pointer. |
| Acceptance | `scripts/ci-129-upgrade.sh` in Release Factory on real v1.0.128 + MySQL. |

No separate bridge ZIP is needed: the 1.0.128 updater already extracts non-vendor paths and runs migrations, which is sufficient to deliver and activate the runtime.

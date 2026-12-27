# FOODEX 1.0.148 — Self-Healing Post-Update Convergence — Release Notes

## Production release
- Dashboard/backend: `1.0.148`; Customer, Driver and Van apps: `1.0.148+148`.
- Fixes web-updater in-memory `LaravelUpdateRuntime` skipping `ArkanPostUpdateConvergenceService::converge()` by running `ensureConvergedForCurrentVersion()` inside fresh CLI Cron ticks (`ArkanRuntimeOrchestrator::tick()`) and exposing `post_update_convergence` in Admin Safe Repair.
- Preserves explicit owner approval, pause/revocation controls, `runtime_authority = false`, and bounded retry backoff on failure.
- Cumulative update (`minimum_current_version: 1.0.141`) supporting `1.0.141 / 1.0.145 / 1.0.146 / 1.0.147 → 1.0.148`.

# FOODEX 1.0.148 Dashboard Update Notes

- **Self-Healing CLI Cron Convergence**: Runs `ArkanPostUpdateConvergenceService::ensureConvergedForCurrentVersion()` in the fresh CLI Cron process so web-updated sites converge automatically even when the old `LaravelUpdateRuntime` was in memory during update.
- **One-Click Admin Safe Repair**: Adds `post_update_convergence` to Diagnostic Center → Repair Center (`Repair All Safe Issues`) without SSH/terminal.
- **Approval & Backoff Safeguards**: Never fabricates Super Admin approval, respects pause/revocation, and records `completed`/`failed` with 2-minute retry backoff.

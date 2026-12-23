# FOODEX v1.0.131 completion branch (#4447)

Branch: `copilot/4447-arkan-131-completion`, based on `feat/4447-arkan-production-131` @ 09b209b.

**Merge policy:** merge into `feat/4447-arkan-production-131` ONLY after all work is fully complete and verified:

- [ ] Release registry recovery path implemented with tests; Repository Policy / policy / required-ci-gate green.
- [ ] Security fixes: safe default for `allow_operational_reads`; Preview tab gated by Super Admin + `ArkanOperationalAccess`.
- [ ] Arkan authority (products, units, barcodes, price tiers, discounts, warehouses, current stock via `dbo.wh_vw_ItemStock2Now`).
- [ ] Customers, invoices, returns, receipts, ledger, reconciliation.
- [ ] Representative -> Driver provisioning with phone auth; type-50 orders; historical dispatch prevention; outbound writes blocked.
- [ ] Centralized map provider config with attribution and graceful failure.
- [ ] Sync control center; idempotent auto-bootstrap/resume; scoped TrustServerCertificate warning.
- [ ] Version 1.0.131, 1.0.130 -> 1.0.131 upgrade tested, Setup/Update ZIP metadata prepared.
- [ ] All required CI checks green on the latest head.

No merge to `main` and no release publication without owner approval.

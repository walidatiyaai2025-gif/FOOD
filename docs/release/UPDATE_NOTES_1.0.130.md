# FOODEX 1.0.130 — Arkan operational integration — Release Notes

## Release candidate — validation pending
- Dashboard/backend: `1.0.130`; Customer, Driver and Van apps: `1.0.130+130`.
- Adds read-side discovery and preview, resumable operational projections and reconciliation controls, with production materialization gated pending certification.
- Adds pending-contact driver mapping for Arkan representatives and scoped driver phone login; source representatives without real phone numbers remain inactive.
- Captures gated order-export intents without sending orders to Arkan. Customer export remains off by default. No source write is enabled by this build.
- Retains the verified v1.0.129 dependency runtime during supported upgrades, without overwriting vendor, storage or environment settings.
- Stock authority, full delivery lifecycle, source write contract and financial reconciliation require verification before production activation. The release is not accepted until exact-head checks and real ZIP installation/upgrade tests pass.

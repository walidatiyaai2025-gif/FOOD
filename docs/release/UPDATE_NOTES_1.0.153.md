# FOODEX 1.0.153 Update Notes

## Arkan operational convergence

- B2B fulfillment now prefers the responsible Driver and uses Van only as fallback.
- Simultaneous active Driver and Van assignments are rejected by the cutover audit.
- B2B catalog, availability, cart and checkout require an explicitly mapped Arkan sales warehouse.
- Configure `ARKAN_CANONICAL_WAREHOUSE_SOURCE_KEY` with the approved `wh_Stores` source key; production evidence identifies source key 17 as the candidate.
- Legacy invoice payments preserve the invoice currency instead of assuming EGP.
- No direct production writes to Arkan are enabled; order/customer outboxes remain approval-gated.

## Release gate

This release must not be published until the final Required CI, fresh-install, upgrade, backup/recovery, mobile and production health checks pass on the same commit.
